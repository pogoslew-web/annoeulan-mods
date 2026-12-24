package query

// Faux serveurs qui répondent octet par octet comme décrit dans la documentation des protocoles.
// Teeworlds, Quake III, SuperTuxKart et TrackMania ont été essayés avec de vrais serveurs.

import (
	"bytes"
	"context"
	"encoding/binary"
	"io"
	"math/rand"
	"net"
	"strings"
	"testing"
	"time"
)

func udpServer(t *testing.T, f func(b []byte) [][]byte) string {
	t.Helper()
	c, err := net.ListenPacket("udp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { c.Close() })
	go func() {
		b := make([]byte, 4096)
		for {
			n, a, err := c.ReadFrom(b)
			if err != nil {
				return
			}
			for _, r := range f(bytes.Clone(b[:n])) {
				c.WriteTo(r, a)
			}
		}
	}()
	return c.LocalAddr().String()
}
func tcpServer(t *testing.T, f func(c net.Conn)) string {
	t.Helper()
	l, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { l.Close() })
	go func() {
		for {
			c, err := l.Accept()
			if err != nil {
				return
			}
			go func() { defer c.Close(); f(c) }()
		}
	}()
	return l.Addr().String()
}
func ask(t *testing.T, proto, addr string) *Info {
	t.Helper()
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	i, err := Query(ctx, proto, addr, Options{})
	if err != nil {
		t.Fatal(proto, err)
	}
	return i
}
func same(t *testing.T, i *Info, name, m string, players, max int, pw bool, first string) {
	t.Helper()
	if i.Name != name || i.Map != m || i.Players != players || i.Max != max || i.Password != pw {
		t.Errorf("reçu %+v", i)
	}
	if first != "" && (len(i.List) == 0 || i.List[0].Name != first) {
		t.Errorf("joueurs %+v", i.List)
	}
}

func a2sInfo() []byte {
	b := []byte("\xff\xff\xff\xffI\x11AnnoeuLan\x00de_dust2\x00cstrike\x00Counter-Strike: Source\x00")
	return append(b, 240, 0, 5, 32, 2, 'd', 'w', 1, 0, '1', 0) // 5 joueurs dont 2 bots
}
func a2sPlayers() []byte {
	b := []byte("\xff\xff\xff\xffD\x02\x00Zoé\x00")
	b = binary.LittleEndian.AppendUint32(b, 7)
	b = append(b, 0, 0, 0x80, 0x3f)
	b = append(b, "\x00BOT Al\x00\x03\x00\x00\x00\x00\x00\x80\x3f"...)
	return b
}
func TestA2S(t *testing.T) {
	for _, split := range []bool{false, true} {
		a := udpServer(t, func(b []byte) [][]byte {
			chal := []byte{1, 2, 3, 4}
			if !bytes.HasSuffix(b, chal) {
				return [][]byte{append([]byte("\xff\xff\xff\xffA"), chal...)}
			}
			r := a2sInfo()
			if b[4] == 'U' {
				r = a2sPlayers()
			}
			if !split {
				return [][]byte{r}
			}
			h := func(n byte) []byte { return []byte{0xfe, 0xff, 0xff, 0xff, 9, 0, 0, 0, 2, n, 0xe0, 4} }
			return [][]byte{append(h(1), r[20:]...), append(h(0), r[:20]...)} // dans le désordre
		})
		i := ask(t, "a2s", a)
		same(t, i, "AnnoeuLan", "de_dust2", 3, 32, true, "Zoé")
		if i.Bots != 2 {
			t.Error("bots", i.Bots)
		}
	}
}

func TestSourceRcon(t *testing.T) {
	pkt := func(id, typ int32, s string) []byte {
		b := binary.LittleEndian.AppendUint32(nil, uint32(10+len(s)))
		b = binary.LittleEndian.AppendUint32(b, uint32(id))
		b = binary.LittleEndian.AppendUint32(b, uint32(typ))
		return append(append(b, s...), 0, 0)
	}
	a := tcpServer(t, func(c net.Conn) {
		for {
			h := make([]byte, 12)
			if _, err := io.ReadFull(c, h); err != nil {
				return
			}
			b := make([]byte, binary.LittleEndian.Uint32(h)-8)
			io.ReadFull(c, b)
			id, typ, s := int32(binary.LittleEndian.Uint32(h[4:])), binary.LittleEndian.Uint32(h[8:]), string(bytes.TrimRight(b, "\x00"))
			switch typ {
			case 3:
				c.Write(pkt(id, 0, ""))
				if s != "bon" {
					id = -1
				}
				c.Write(pkt(id, 2, ""))
			case 2:
				c.Write(pkt(id, 0, "début "+s+" "))
				c.Write(pkt(id, 0, "fin"))
			case 0: // paquet vide renvoyé tel quel : fin de réponse
				c.Write(pkt(id, 0, ""))
			}
		}
	})
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	if s, err := RconSource(ctx, a, "bon", "status"); err != nil || strings.TrimSpace(s) != "début status fin" {
		t.Errorf("%q %v", s, err)
	}
	if _, err := RconSource(ctx, a, "faux", "status"); err == nil {
		t.Error("mauvais mot de passe accepté")
	}
}

func TestQuakeRcon(t *testing.T) {
	a := udpServer(t, func(b []byte) [][]byte {
		if !strings.Contains(string(b), "rcon bon") && !strings.Contains(string(b), `rcon "bon"`) {
			return [][]byte{[]byte("\xff\xff\xff\xffprint\nBad rconpassword.\n")}
		}
		return [][]byte{[]byte("\xff\xff\xff\xffprint\nmap: q3dm17\n"), []byte("\xff\xff\xff\xffprint\nsuite\n")}
	})
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	if s, err := RconQuake(ctx, a, "bon", "status"); err != nil || s != "map: q3dm17\nsuite\n" {
		t.Errorf("%q %v", s, err)
	}
	if _, err := RconQuake(ctx, a, "faux", "status"); err == nil {
		t.Error("mauvais mot de passe accepté")
	}
}

func TestGameSpy1(t *testing.T) {
	a := udpServer(t, func(b []byte) [][]byte {
		return [][]byte{
			[]byte(`\playername_0\Zoé X\score_0\12\team_0\1\playername_1\Max\score_1\3\final\\queryid\55.2`),
			[]byte(`\gamename\bfield1942\hostname\AnnoeuLan 1942\mapname\wake\gametype\conquest\numplayers\2\maxplayers\32\password\1\queryid\55.1`)}
	})
	same(t, ask(t, "gamespy1", a), "AnnoeuLan 1942", "wake", 2, 32, true, "Zoé X")
}

func TestGameSpy2(t *testing.T) {
	a := udpServer(t, func(b []byte) [][]byte {
		r := append([]byte{0}, b[3:7]...)
		if b[7] == 0 {
			return [][]byte{append(r, "\x00\x01player_\x00score_\x00\x00Zoe\x0025\x00\x00"...)}
		}
		r = append(r, "hostname\x00Halo LAN\x00mapname\x00bloodgulch\x00gametype\x00Slayer\x00numplayers\x001\x00maxplayers\x0016\x00password\x000\x00\x00\x00"...)
		return [][]byte{r}
	})
	same(t, ask(t, "gamespy2", a), "Halo LAN", "bloodgulch", 1, 16, false, "Zoe")
}

func TestGameSpy3(t *testing.T) {
	a := udpServer(t, func(b []byte) [][]byte {
		if b[2] == 9 {
			return [][]byte{append(append([]byte{9}, b[3:7]...), "-1234567\x00"...)}
		}
		n := int32(-1234567)
		if len(b) < 11 || binary.BigEndian.Uint32(b[7:]) != uint32(n) {
			return nil
		}
		r := append([]byte{0}, b[3:7]...)
		r = append(r, "splitnum\x00\x80\x00hostname\x00BF2 LAN\x00mapname\x00Strike At Karkand\x00numplayers\x001\x00maxplayers\x0064\x00password\x001\x00\x00"...)
		r = append(r, "\x01player_\x00\x00Zoe\x00\x00score_\x00\x0040\x00\x00\x00\x02\x00"...)
		return [][]byte{r}
	})
	same(t, ask(t, "gamespy3", a), "BF2 LAN", "Strike At Karkand", 1, 64, true, "Zoe")
}

func TestUnreal2(t *testing.T) {
	str := func(s string) []byte { return append(append([]byte{byte(len(s) + 1)}, s...), 0) }
	le := func(n uint32) []byte { return binary.LittleEndian.AppendUint32(nil, n) }
	a := udpServer(t, func(b []byte) [][]byte {
		r := []byte{0x80, 0, 0, 0, b[4]}
		switch b[4] {
		case 0:
			r = append(r, le(0)...)
			r = append(r, str("")...)
			r = append(r, le(7707)...)
			r = append(r, le(7708)...)
			r = append(r, str("KF LAN")...)
			r = append(r, str("KF-Farm")...)
			r = append(r, str("KFGameType")...)
			r = append(r, le(1)...)
			r = append(r, le(6)...)
		case 1:
			r = append(r, str("GamePassword")...)
			r = append(r, str("True")...)
		case 2:
			r = append(r, le(1)...)
			r = append(r, str("Zoe")...)
			r = append(r, le(20)...)
			r = append(r, le(99)...)
			r = append(r, le(0)...)
		}
		return [][]byte{r}
	})
	i := ask(t, "unreal2", a)
	same(t, i, "KF LAN", "KF-Farm", 1, 6, i.Password, "Zoe")
}

func TestASE(t *testing.T) {
	s := func(l ...string) (b []byte) {
		for _, x := range l {
			b = append(append(b, byte(len(x)+1)), x...)
		}
		return
	}
	a := udpServer(t, func(b []byte) [][]byte {
		r := append([]byte("EYE1"), s("farcry2", "9000", "FC2 LAN", "dm", "Dune", "1.0", "1", "1", "16")...)
		r = append(r, 1)
		r = append(r, 1|8)
		return [][]byte{append(r, s("Zoe", "4")...)}
	})
	same(t, ask(t, "ase", a), "FC2 LAN", "Dune", 1, 16, true, "Zoe")
}

func TestMinecraft(t *testing.T) {
	a := tcpServer(t, func(c net.Conn) {
		b := make([]byte, 512)
		c.Read(b)
		js := `{"version":{"name":"1.21"},"players":{"max":20,"online":1,"sample":[{"name":"Zoe","id":"x"}]},"description":{"text":"","extra":[{"text":"Anno"},{"text":"euLan"}]},"favicon":"` + strings.Repeat("A", 9000) + `"}`
		p := append(varint([]byte{0}, uint32(len(js))), js...)
		p = append(varint(nil, uint32(len(p))), p...)
		c.Write(p[:100])
		time.Sleep(20 * time.Millisecond)
		c.Write(p[100:])
		io.Copy(io.Discard, c)
	})
	same(t, ask(t, "minecraft", a), "AnnoeuLan", "", 1, 20, false, "Zoe")
}

// Des réponses abîmées ne doivent ni bloquer ni faire tomber le panneau.
func TestGarbage(t *testing.T) {
	r := rand.New(rand.NewSource(1))
	seeds := [][]byte{a2sInfo(), a2sPlayers(), []byte("\xff\xff\xff\xffstatusResponse\n\\sv_hostname\\x\n0 0 \"a"), []byte("EYE1\x05"), []byte("\x00\x01\x01\x01\x01splitnum\x00\x80"), []byte("\x80\x00\x00\x00\x00\xff"), []byte(`\a\b\queryid\1.1\final\`)}
	udp := udpServer(t, func([]byte) [][]byte {
		b := bytes.Clone(seeds[r.Intn(len(seeds))])
		for range r.Intn(6) {
			b[r.Intn(len(b))] = byte(r.Intn(256))
		}
		return [][]byte{b[:1+r.Intn(len(b))]}
	})
	tcp := tcpServer(t, func(c net.Conn) { b := make([]byte, 64); rand.Read(b); c.Write(b) })
	done := make(chan bool)
	n := 0
	for _, p := range []string{"a2s", "quake3", "gamespy1", "gamespy2", "gamespy3", "unreal2", "ase", "teeworlds", "stk"} {
		for range 12 {
			n++
			go func() {
				ctx, c := context.WithTimeout(context.Background(), 300*time.Millisecond)
				defer c()
				Query(ctx, p, udp, Options{})
				done <- true
			}()
		}
	}
	for _, p := range []string{"minecraft", "trackmania"} {
		n++
		go func() {
			ctx, c := context.WithTimeout(context.Background(), 300*time.Millisecond)
			defer c()
			Query(ctx, p, tcp, Options{})
			done <- true
		}()
	}
	for range n {
		select {
		case <-done:
		case <-time.After(5 * time.Second):
			t.Fatal("une lecture reste bloquée")
		}
	}
}
