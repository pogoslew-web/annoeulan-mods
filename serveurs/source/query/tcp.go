package query

import (
	"bufio"
	"bytes"
	"context"
	"encoding/binary"
	"encoding/json"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// ---- Minecraft (Java)

func varint(b []byte, v uint32) []byte {
	for v >= 0x80 {
		b = append(b, byte(v)|0x80)
		v >>= 7
	}
	return append(b, byte(v))
}
func readVarint(r io.ByteReader) (int, error) {
	v := uint32(0)
	for i := 0; i < 5; i++ {
		c, err := r.ReadByte()
		if err != nil {
			return 0, err
		}
		v |= uint32(c&0x7f) << (7 * i)
		if c&0x80 == 0 {
			return int(int32(v)), nil
		}
	}
	return 0, errors.New("nombre trop long")
}

var reMcColor = regexp.MustCompile("§.")

func mcText(v any) string {
	switch t := v.(type) {
	case string:
		return reMcColor.ReplaceAllString(t, "")
	case []any:
		s := ""
		for _, x := range t {
			s += mcText(x)
		}
		return s
	case map[string]any:
		return mcText(t["text"]) + mcText(t["extra"])
	}
	return ""
}

func Minecraft(ctx context.Context, addr string, _ Options) (*Info, error) {
	host, port, err := net.SplitHostPort(addr)
	if err != nil {
		return nil, err
	}
	c, err := dialTCP(ctx, addr, 3*time.Second)
	if err != nil {
		return nil, err
	}
	defer c.Close()
	p, _ := strconv.Atoi(port)
	h := varint([]byte{0}, 0xffffffff)
	h = append(varint(h, uint32(len(host))), host...)
	h = append(binary.BigEndian.AppendUint16(h, uint16(p)), 1)
	if _, err = c.Write(append(append(varint(nil, uint32(len(h))), h...), 1, 0)); err != nil {
		return nil, err
	}
	r := bufio.NewReader(c)
	if _, err = readVarint(r); err != nil {
		return nil, err
	}
	if id, err := readVarint(r); err != nil || id != 0 {
		return nil, errors.New("réponse inconnue")
	}
	n, err := readVarint(r)
	if err != nil || n < 2 || n > 1<<20 {
		return nil, errors.New("réponse illisible")
	}
	b := make([]byte, n)
	if _, err = io.ReadFull(r, b); err != nil {
		return nil, err
	}
	var d struct {
		Version struct{ Name string }
		Players struct {
			Max, Online int
			Sample      []struct{ Name string }
		}
		Description any
	}
	if err = json.Unmarshal(b, &d); err != nil {
		return nil, err
	}
	in := &Info{Name: mcText(d.Description), Mode: d.Version.Name, Players: d.Players.Online, Max: d.Players.Max}
	for _, s := range d.Players.Sample {
		in.List = append(in.List, Player{Name: s.Name, ID: s.Name})
	}
	return in, nil
}

// ---- RCON des jeux Source

func RconSource(ctx context.Context, addr, password, cmd string) (string, error) {
	c, err := dialTCP(ctx, addr, 4*time.Second)
	if err != nil {
		return "", err
	}
	defer c.Close()
	send := func(id, typ int32, body string) error {
		b := binary.LittleEndian.AppendUint32(nil, uint32(len(body)+10))
		b = binary.LittleEndian.AppendUint32(b, uint32(id))
		b = binary.LittleEndian.AppendUint32(b, uint32(typ))
		_, err := c.Write(append(append(b, body...), 0, 0))
		return err
	}
	recv := func() (id, typ int32, body string, err error) {
		var h [12]byte
		if _, err = io.ReadFull(c, h[:]); err != nil {
			return
		}
		n := int(binary.LittleEndian.Uint32(h[:])) - 8
		if n < 0 || n > 1<<16 {
			return 0, 0, "", errors.New("réponse illisible")
		}
		b := make([]byte, n)
		if _, err = io.ReadFull(c, b); err != nil {
			return
		}
		return int32(binary.LittleEndian.Uint32(h[4:])), int32(binary.LittleEndian.Uint32(h[8:])), text(bytes.TrimRight(b, "\x00")), nil
	}
	if err = send(1, 3, password); err != nil {
		return "", err
	}
	for {
		id, typ, _, err := recv()
		if err != nil {
			return "", err
		}
		if typ == 2 {
			if id == -1 {
				return "", errors.New("mot de passe RCON refusé")
			}
			break
		}
	}
	// Un second paquet vide marque la fin d'une réponse découpée
	if err = send(2, 2, cmd); err != nil {
		return "", err
	}
	if err = send(3, 0, ""); err != nil {
		return "", err
	}
	out := ""
	for len(out) < 1<<20 {
		id, _, body, err := recv()
		if err != nil {
			if out != "" || isQuit(cmd) {
				return out, nil
			}
			return "", err
		}
		if id == 3 {
			break
		}
		if id == 2 {
			out += body
		}
	}
	return out, nil
}

func isQuit(cmd string) bool { return cmd == "quit" || cmd == "exit" }

// ---- RCON de Quake III et Call of Duty

func RconQuake(ctx context.Context, addr, password, cmd string) (string, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return "", err
	}
	defer u.close()
	u.c.SetReadDeadline(time.Now().Add(2500 * time.Millisecond))
	b, err := u.ask([]byte("\xff\xff\xff\xffrcon \"" + password + "\" " + cmd))
	if err != nil {
		if isQuit(cmd) {
			return "", nil
		}
		return "", err
	}
	out := ""
	for err == nil && len(out) < 1<<20 {
		s := text(bytes.TrimPrefix(b, []byte("\xff\xff\xff\xff")))
		s = strings.TrimPrefix(s, "print\n")
		out += s
		u.c.SetReadDeadline(time.Now().Add(250 * time.Millisecond))
		b, err = u.recv()
	}
	if l := strings.ToLower(out); strings.HasPrefix(l, "bad rcon") || strings.HasPrefix(l, "invalid password") {
		return "", errors.New("mot de passe RCON refusé")
	}
	return Uncolor(out), nil
}

// ---- Console distante de Teeworlds (econ)

func Econ(ctx context.Context, addr, password, cmd string) (string, error) {
	c, err := dialTCP(ctx, addr, 4*time.Second)
	if err != nil {
		return "", err
	}
	defer c.Close()
	r := bufio.NewReader(c)
	line := func(d time.Duration) (string, error) {
		c.SetReadDeadline(time.Now().Add(d))
		s, err := r.ReadString('\n')
		return strings.TrimRight(strings.ReplaceAll(s, "\x00", ""), "\r\n"), err
	}
	if _, err = line(2 * time.Second); err != nil {
		return "", err
	}
	fmt.Fprintf(c, "%s\n", password)
	for {
		s, err := line(2 * time.Second)
		if err != nil || strings.HasPrefix(s, "Wrong password") {
			return "", errors.New("console refusée")
		}
		if strings.HasPrefix(s, "Authentication successful") {
			break
		}
	}
	fmt.Fprintf(c, "%s\n", cmd)
	out := ""
	for len(out) < 1<<20 {
		s, err := line(300 * time.Millisecond)
		if err != nil {
			break
		}
		if !strings.Contains(s, "][server]: cid=") && !strings.Contains(s, "[econ]: cid=") {
			out += s + "\n"
		}
	}
	return out, nil
}

// ---- TrackMania (GBXRemote 2)

type gbx struct {
	c  net.Conn
	id uint32
}

func dialGbx(ctx context.Context, addr, password string) (*gbx, error) {
	c, err := dialTCP(ctx, addr, 4*time.Second)
	if err != nil {
		return nil, err
	}
	var h [4]byte
	if _, err = io.ReadFull(c, h[:]); err == nil {
		if n := binary.LittleEndian.Uint32(h[:]); n > 64 {
			err = errors.New("ce n'est pas un serveur TrackMania")
		} else {
			b := make([]byte, n)
			if _, err = io.ReadFull(c, b); err == nil && string(b) != "GBXRemote 2" {
				err = errors.New("version de protocole inconnue")
			}
		}
	}
	g := &gbx{c, 0x80000000}
	if err == nil && password != "" {
		_, err = g.call("Authenticate", "SuperAdmin", password)
	}
	if err != nil {
		c.Close()
		return nil, err
	}
	return g, nil
}

type xval struct {
	Chars  string  `xml:",chardata"`
	Str    *string `xml:"string"`
	Int    *string `xml:"int"`
	I4     *string `xml:"i4"`
	Bool   *string `xml:"boolean"`
	Double *string `xml:"double"`
	Struct *struct {
		Members []struct {
			Name  string `xml:"name"`
			Value xval   `xml:"value"`
		} `xml:"member"`
	} `xml:"struct"`
	Array *struct {
		Data struct {
			Values []xval `xml:"value"`
		} `xml:"data"`
	} `xml:"array"`
}

func (v xval) any() any {
	switch {
	case v.Struct != nil:
		m := map[string]any{}
		for _, x := range v.Struct.Members {
			m[x.Name] = x.Value.any()
		}
		return m
	case v.Array != nil:
		a := []any{}
		for _, x := range v.Array.Data.Values {
			a = append(a, x.any())
		}
		return a
	case v.Int != nil:
		return atoi(*v.Int)
	case v.I4 != nil:
		return atoi(*v.I4)
	case v.Bool != nil:
		return *v.Bool == "1"
	case v.Double != nil:
		return *v.Double
	case v.Str != nil:
		return *v.Str
	}
	return strings.TrimSpace(v.Chars)
}

func (g *gbx) call(method string, args ...any) (any, error) {
	var b bytes.Buffer
	b.WriteString(`<?xml version="1.0" encoding="utf-8"?><methodCall><methodName>` + method + `</methodName><params>`)
	for _, a := range args {
		b.WriteString("<param><value>")
		switch v := a.(type) {
		case int:
			fmt.Fprintf(&b, "<int>%d</int>", v)
		case bool:
			n := 0
			if v {
				n = 1
			}
			fmt.Fprintf(&b, "<boolean>%d</boolean>", n)
		default:
			b.WriteString("<string>")
			xml.EscapeText(&b, []byte(fmt.Sprint(v)))
			b.WriteString("</string>")
		}
		b.WriteString("</value></param>")
	}
	b.WriteString("</params></methodCall>")
	g.id++
	h := binary.LittleEndian.AppendUint32(nil, uint32(b.Len()))
	h = binary.LittleEndian.AppendUint32(h, g.id)
	if _, err := g.c.Write(append(h, b.Bytes()...)); err != nil {
		return nil, err
	}
	for {
		var h [8]byte
		if _, err := io.ReadFull(g.c, h[:]); err != nil {
			return nil, err
		}
		n := binary.LittleEndian.Uint32(h[:])
		if n > 4<<20 {
			return nil, errors.New("réponse trop longue")
		}
		d := make([]byte, n)
		if _, err := io.ReadFull(g.c, d); err != nil {
			return nil, err
		}
		if binary.LittleEndian.Uint32(h[4:]) != g.id {
			continue // événement du serveur
		}
		var r struct {
			Params []xval `xml:"params>param>value"`
			Fault  *xval  `xml:"fault>value"`
		}
		if err := xml.Unmarshal(d, &r); err != nil {
			return nil, err
		}
		if r.Fault != nil {
			m, _ := r.Fault.any().(map[string]any)
			return nil, fmt.Errorf("%v", m["faultString"])
		}
		if len(r.Params) == 0 {
			return nil, nil
		}
		return r.Params[0].any(), nil
	}
}

var reTm = regexp.MustCompile(`(?i)\$([0-9a-f]{3}|[a-z<>])`)

func Trackmania(ctx context.Context, addr string, o Options) (*Info, error) {
	g, err := dialGbx(ctx, addr, o.Password)
	if err != nil {
		return nil, err
	}
	defer g.c.Close()
	get := func(m string, args ...any) map[string]any {
		if err != nil {
			return nil
		}
		var v any
		v, err = g.call(m, args...)
		x, _ := v.(map[string]any)
		return x
	}
	str := func(v any) string { s, _ := v.(string); return reTm.ReplaceAllString(s, "") }
	num := func(v any) int { n, _ := v.(int); return n }
	opt, ch, gi := get("GetServerOptions"), get("GetCurrentChallengeInfo"), get("GetCurrentGameInfo")
	if err != nil {
		return nil, err
	}
	in := &Info{Name: str(opt["Name"]), Map: str(ch["Name"]), Max: num(opt["CurrentMaxPlayers"]), Password: str(opt["Password"]) != "" && opt["Password"] != "No password"}
	if m := num(gi["GameMode"]); m >= 0 && m < 6 {
		in.Mode = []string{"Manches", "Contre la montre", "Équipes", "Tours", "Cascades", "Coupe"}[m]
	}
	v, err := g.call("GetPlayerList", 200, 0)
	if err != nil {
		return nil, err
	}
	l, _ := v.([]any)
	for _, x := range l {
		m, _ := x.(map[string]any)
		login, _ := m["Login"].(string)
		in.List = append(in.List, Player{ID: login, Name: str(m["NickName"])})
	}
	in.Players = len(in.List)
	return in, nil
}

// TrackmaniaCommand : « Methode argument argument… », les arguments entre guillemets restent entiers.
func TrackmaniaCommand(ctx context.Context, addr, password, cmd string) (string, error) {
	g, err := dialGbx(ctx, addr, password)
	if err != nil {
		return "", err
	}
	defer g.c.Close()
	f := SplitArgs(cmd)
	if len(f) == 0 {
		return "", nil
	}
	args := []any{}
	for _, a := range f[1:] {
		if n, err := strconv.Atoi(a); err == nil {
			args = append(args, n)
		} else if a == "true" || a == "false" {
			args = append(args, a == "true")
		} else {
			args = append(args, a)
		}
	}
	v, err := g.call(f[0], args...)
	if err != nil {
		return "", err
	}
	b, _ := json.MarshalIndent(v, "", "  ")
	return string(b), nil
}

func SplitArgs(s string) []string {
	var out []string
	cur, in, has := "", false, false
	for _, c := range s {
		switch {
		case c == '"':
			in, has = !in, true
		case c == ' ' && !in:
			if has || cur != "" {
				out = append(out, cur)
			}
			cur, has = "", false
		default:
			cur += string(c)
		}
	}
	if has || cur != "" {
		out = append(out, cur)
	}
	return out
}
