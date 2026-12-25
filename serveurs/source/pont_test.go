package main

import (
	"bytes"
	"context"
	"fmt"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"testing/fstest"
	"time"

	"github.com/coder/websocket"
)

func TestLocalAddr(t *testing.T) {
	for _, c := range []struct {
		player string
		direct bool
		want   string
	}{
		{"127.0.0.1", true, "127.0.0.1"},
		{"::1", true, "127.0.0.1"},
		{"127.0.0.1", false, "127.128.0.1"}, // par un relais : jamais les droits du PC serveur
		{"192.168.0.10", true, "127.168.0.10"},
		{"169.254.7.9", true, "127.254.7.9"},
		{"10.0.0.1", true, "127.128.0.1"},
		{"10.255.255.255", true, "127.255.255.254"},
	} {
		if got := localAddr(netip.MustParseAddr(c.player), c.direct).String(); got != c.want {
			t.Errorf("%s : %s au lieu de %s", c.player, got, c.want)
		}
	}
	a, b := netip.MustParseAddr("fe80::1"), netip.MustParseAddr("fe80::2")
	if x := localAddr(a, true); x == localAddr(b, true) || x.String() == "127.0.0.1" {
		t.Error("IPv6", x)
	}
}

func TestPlayerAddr(t *testing.T) {
	r := httptest.NewRequest("GET", "/pont", nil)
	r.RemoteAddr = "192.168.0.10:5000"
	r.Header.Set("X-Forwarded-For", "127.0.0.1") // un joueur qui veut se faire passer pour le PC serveur
	if a, direct := playerAddr(r); a.String() != "192.168.0.10" || direct {
		t.Error(a, direct)
	}
	r.RemoteAddr = "127.0.0.1:5000" // Apache ajoute l'adresse qu'il a vue
	r.Header.Set("X-Forwarded-For", "127.0.0.1, 192.168.0.11")
	if a, direct := playerAddr(r); a.String() != "192.168.0.11" || direct {
		t.Error(a, direct)
	}
}

// echo : un faux serveur de jeu qui renvoie ce qu'il reçoit.
func echo(t *testing.T) (uint16, *int) {
	c, err := net.ListenPacket("udp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { c.Close() })
	n := new(int)
	go func() {
		b := make([]byte, 2048)
		for {
			l, a, err := c.ReadFrom(b)
			if err != nil {
				return
			}
			*n++
			c.WriteTo(b[:l], a)
		}
	}()
	return uint16(c.LocalAddr().(*net.UDPAddr).Port), n
}

func msg(port uint16, data []byte) []byte {
	return append([]byte{byte(port >> 8), byte(port)}, data...)
}

func TestBridge(t *testing.T) {
	good, _ := echo(t)
	other, hits := echo(t)
	s := httptest.NewServer(newBridge(good, good))
	defer s.Close()
	url := "ws" + strings.TrimPrefix(s.URL, "http")
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()

	ws, _, err := websocket.Dial(ctx, url, nil)
	if err != nil {
		t.Fatal(err)
	}
	ws.Write(ctx, websocket.MessageBinary, msg(other, []byte("interdit")))
	ws.Write(ctx, websocket.MessageText, []byte("du texte"))
	ws.Write(ctx, websocket.MessageBinary, []byte{1})
	ws.Write(ctx, websocket.MessageBinary, msg(good, []byte("bonjour")))
	if _, m, err := ws.Read(ctx); err != nil || !bytes.Equal(m, msg(good, []byte("bonjour"))) {
		t.Fatal(m, err)
	}
	if *hits != 0 {
		t.Error("un autre port de ce PC a été atteint")
	}
	// trop grand : la connexion est coupée
	ws.Write(ctx, websocket.MessageBinary, msg(good, make([]byte, maxPacket+1)))
	if _, _, err := ws.Read(ctx); err == nil {
		t.Error("un message trop grand passe")
	}

	// la page d'un autre site n'a pas accès
	_, r, err := websocket.Dial(ctx, url, &websocket.DialOptions{HTTPHeader: http.Header{"Origin": {"http://ailleurs.example"}}})
	if err == nil || r == nil || r.StatusCode != http.StatusForbidden {
		t.Error("autre origine acceptée")
	}
}

func TestLimitPerPlayer(t *testing.T) {
	b := newBridge(1, 1)
	a := netip.MustParseAddr("192.168.0.10")
	for i := 0; i < maxPerIP; i++ {
		if !b.enter(a) {
			t.Fatal(i)
		}
	}
	if b.enter(a) {
		t.Error("trop de connexions acceptées")
	}
	if !b.enter(netip.MustParseAddr("192.168.0.11")) {
		t.Error("un autre joueur est bloqué")
	}
	for i := 0; i < maxPerIP; i++ {
		b.leave(a)
	}
	if len(b.perIP) != 1 || b.total != 1 {
		t.Error("compte faux", b.perIP, b.total)
	}
}

func TestPage(t *testing.T) {
	s := httptest.NewServer(twHandler(twFiles, 8303, func(p int) twParty { return twParty{Port: p} }))
	defer s.Close()
	r, err := http.Get(s.URL + "/")
	if err != nil || r.StatusCode != 200 || r.Header.Get("Cache-Control") != "no-store" {
		t.Error(r, err)
	}
	if r, _ := http.Get(s.URL + "/teeworlds.wasm"); r.StatusCode != 200 || r.Header.Get("Content-Type") != "application/wasm" {
		t.Error("wasm", r.StatusCode, r.Header.Get("Content-Type"))
	}
	if r, _ := http.Get(s.URL + "/../main.go"); r.StatusCode != 404 {
		t.Error("fichier hors de la page", r.StatusCode)
	}
}

func TestTWAccess(t *testing.T) {
	h := twHandler(twFiles, 8305, func(p int) twParty { return twParty{Port: p} })
	for _, c := range []struct {
		ip, host, path string
		code           int
		body           string
	}{
		{"192.168.0.10", "192.168.0.1:8305", "/partie.json", 200, `{"port":8305,"name":"","mode":"","map":"","players":0,"max":0}`},
		{"169.254.7.9", "169.254.1.10:8305", "/", 200, "Teeworlds"},
		{"127.0.0.1", "localhost:8305", "/", 200, "Teeworlds"},
		{"127.0.0.1", "piege.example:8305", "/", 403, ""},
		{"192.168.0.10", "piege.example", "/pont", 403, ""},
		{"8.8.8.8", "192.168.0.1:8305", "/", 403, ""},
		{"192.168.0.10", "192.168.0.1:8305", "/licences/", 404, ""},
		{"192.168.0.10", "192.168.0.1:8305", "/main.go", 404, ""},
		{"192.168.0.10", "192.168.0.1:8305", "/x.exe", 404, ""},
		{"192.168.0.10", "192.168.0.1:8305", "/page.js", 200, "jeu"},
	} {
		r := httptest.NewRequest("GET", c.path, nil)
		r.RemoteAddr, r.Host = c.ip+":5000", c.host
		w := httptest.NewRecorder()
		h.ServeHTTP(w, r)
		if w.Code != c.code || !strings.Contains(w.Body.String(), c.body) {
			t.Errorf("%+v : %d %.80s", c, w.Code, w.Body.String())
		}
	}
}

var twFiles = fstest.MapFS{"index.html": {Data: []byte("<title>Teeworlds</title>")}, "page.js": {Data: []byte("jeu()")}, "x.exe": {Data: []byte("MZ")},
	"main.go": {Data: []byte("x")}, "licences/a.txt": {Data: []byte("x")}, "teeworlds.wasm": {Data: []byte("x")}}

func TestTWSetup(t *testing.T) {
	a := testApp(t)
	dir := t.TempDir()
	a.twSetup(dir) // jeu absent : rien
	if len(a.store.c.Servers) != 0 {
		t.Fatal("serveur sans jeu")
	}
	os.MkdirAll(filepath.Join(dir, "page"), 0o755)
	for _, f := range []string{"page/index.html", "teeworlds_partie.exe", "teeworlds_partie"} {
		os.WriteFile(filepath.Join(dir, f), nil, 0o755)
	}
	a.twSetup(dir)
	a.twSetup(dir)
	if len(a.store.c.Servers) != 1 || a.store.c.Servers[0].Game != twGame || !a.store.c.Servers[0].Public {
		t.Fatalf("%+v", a.store.c.Servers)
	}
	if l := a.firewallExes(); len(l) != 1 {
		t.Error("le serveur de jeu n'écoute que sur ce PC : pas de règle", l)
	}
	a.store.edit(func(c *Config) error { c.Servers = nil; return nil })
	a.twSetup(dir) // supprimé par l'organisateur : ne revient pas
	if len(a.store.c.Servers) != 0 {
		t.Error("revenu")
	}
}

func TestTWPages(t *testing.T) {
	a := testApp(t)
	dir := t.TempDir()
	os.MkdirAll(filepath.Join(dir, "page"), 0o755)
	os.WriteFile(filepath.Join(dir, "page", "index.html"), []byte("Teeworlds"), 0o644)
	l, _ := net.Listen("tcp", ":0")
	port := l.Addr().(*net.TCPAddr).Port
	l.Close()
	a.store.edit(func(c *Config) error { c.Servers = []*Server{{ID: "w", Game: twGame}}; return nil })
	done := make(chan bool)
	go func() { a.twPages(); close(done) }()
	set := func(r *Run) { a.mu.Lock(); a.lv("w").Run = r; a.mu.Unlock() }
	is := func(want bool) {
		t.Helper()
		for range 40 {
			r, err := http.Get(fmt.Sprintf("http://127.0.0.1:%d/", port))
			if err == nil {
				r.Body.Close()
			}
			if (err == nil && r.StatusCode == 200) == want {
				return
			}
			time.Sleep(50 * time.Millisecond)
		}
		t.Fatal("page ouverte attendue :", want)
	}
	run := &Run{Exe: filepath.Join(dir, "x"), Ports: map[string]int{"port": port}}
	is(false)
	set(run)
	is(true)
	set(nil)
	is(false)
	set(run)
	is(true)
	close(a.quit)
	<-done
	is(false)
}
