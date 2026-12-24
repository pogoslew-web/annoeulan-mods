// Package query interroge les serveurs de jeux (nom, carte, joueurs) et leur envoie des commandes.
package query

import (
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"math/rand/v2"
	"net"
	"regexp"
	"strings"
	"time"
	"unicode/utf16"
	"unicode/utf8"
)

type Player struct {
	ID    string `json:"id,omitempty"` // pour l'exclusion
	Name  string `json:"name"`
	Score int    `json:"score"`
	Bot   bool   `json:"bot,omitempty"`
}

type Info struct {
	Name     string   `json:"name"`
	Map      string   `json:"map"`
	Mode     string   `json:"mode"`
	Players  int      `json:"players"` // humains
	Bots     int      `json:"bots"`
	Max      int      `json:"max"`
	Password bool     `json:"password"`
	List     []Player `json:"list"`
	Ping     int      `json:"ping"` // ms
}

type Options struct{ Password string }

var protocols = map[string]func(context.Context, string, Options) (*Info, error){
	"a2s": A2S, "quake3": Quake3, "gamespy1": GameSpy1, "gamespy2": GameSpy2, "gamespy3": GameSpy3,
	"unreal2": Unreal2, "ase": ASE, "minecraft": Minecraft, "teeworlds": Teeworlds, "trackmania": Trackmania, "stk": SuperTuxKart,
}

func Known(proto string) bool { _, ok := protocols[proto]; return ok }

// Query interroge un serveur. Une réponse mal formée donne une erreur, jamais un plantage du panneau.
func Query(ctx context.Context, proto, addr string, o Options) (info *Info, err error) {
	f := protocols[proto]
	if f == nil {
		return nil, fmt.Errorf("protocole inconnu : %s", proto)
	}
	defer func() {
		if r := recover(); r != nil {
			info, err = nil, fmt.Errorf("réponse illisible (%v)", r)
		}
	}()
	start := time.Now()
	info, err = f(ctx, addr, o)
	if err != nil {
		return nil, err
	}
	if info.Ping == 0 {
		info.Ping = int(time.Since(start).Milliseconds())
	}
	info.Name, info.Map, info.Mode = clean(info.Name), clean(info.Map), clean(info.Mode)
	if info.List == nil {
		info.List = []Player{}
	}
	if len(info.List) > 256 {
		info.List = info.List[:256]
	}
	for i := range info.List {
		info.List[i].Name = clean(info.List[i].Name)
	}
	info.Players, info.Bots, info.Max = max(info.Players, 0), max(info.Bots, 0), max(info.Max, 0)
	return info, nil
}

func clean(s string) string {
	s = strings.Map(func(r rune) rune {
		if r < 32 || r == 127 || r == utf8.RuneError {
			return -1
		}
		return r
	}, s)
	if r := []rune(s); len(r) > 120 {
		s = string(r[:120])
	}
	return strings.TrimSpace(s)
}

// text : UTF-8 si valide, sinon Latin-1 (vieux jeux).
func text(b []byte) string {
	if utf8.Valid(b) {
		return string(b)
	}
	r := make([]rune, len(b))
	for i, c := range b {
		r[i] = rune(c)
	}
	return string(r)
}

var errShort = errors.New("réponse trop courte")

type reader struct {
	b   []byte
	bad bool
}

func (r *reader) take(n int) []byte {
	if n < 0 || n > len(r.b) {
		r.bad, r.b = true, nil
		return make([]byte, max(0, min(n, 8)))
	}
	x := r.b[:n]
	r.b = r.b[n:]
	return x
}
func (r *reader) u8() int    { return int(r.take(1)[0]) }
func (r *reader) u16() int   { return int(binary.LittleEndian.Uint16(r.take(2))) }
func (r *reader) i32() int   { return int(int32(binary.LittleEndian.Uint32(r.take(4)))) }
func (r *reader) b16() int   { return int(binary.BigEndian.Uint16(r.take(2))) }
func (r *reader) done() bool { return len(r.b) == 0 }
func (r *reader) str() string {
	for i, c := range r.b {
		if c == 0 {
			s := text(r.b[:i])
			r.b = r.b[i+1:]
			return s
		}
	}
	s := text(r.b)
	r.bad, r.b = true, nil
	return s
}

type udp struct {
	c    net.Conn
	stop func() bool
}

func dialUDP(ctx context.Context, addr string) (*udp, error) {
	var d net.Dialer
	c, err := d.DialContext(ctx, "udp", addr)
	if err != nil {
		return nil, err
	}
	dl, ok := ctx.Deadline()
	if !ok {
		dl = time.Now().Add(2 * time.Second)
	}
	c.SetDeadline(dl)
	return &udp{c, context.AfterFunc(ctx, func() { c.SetDeadline(time.Now()) })}, nil
}
func (u *udp) close() { u.stop(); u.c.Close() }
func (u *udp) recv() ([]byte, error) {
	b := make([]byte, 65536)
	n, err := u.c.Read(b)
	return b[:n], err
}
func (u *udp) ask(p []byte) ([]byte, error) {
	if _, err := u.c.Write(p); err != nil {
		return nil, err
	}
	return u.recv()
}

func dialTCP(ctx context.Context, addr string, d time.Duration) (net.Conn, error) {
	var dl net.Dialer
	dl.Timeout = d
	c, err := dl.DialContext(ctx, "tcp", addr)
	if err != nil {
		return nil, err
	}
	end := time.Now().Add(d)
	if t, ok := ctx.Deadline(); ok && t.Before(end) {
		end = t
	}
	c.SetDeadline(end)
	return c, nil
}

func rnd() uint32 { return rand.Uint32()&0x7fffffff | 1 }

func utf16le(b []byte) string {
	u := make([]uint16, len(b)/2)
	for i := range u {
		u[i] = binary.LittleEndian.Uint16(b[2*i:])
	}
	return string(utf16.Decode(u))
}

var reQuakeColor = regexp.MustCompile(`\^[0-9a-zA-Z]`)

func Uncolor(s string) string { return reQuakeColor.ReplaceAllString(s, "") }
