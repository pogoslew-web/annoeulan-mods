package main

import (
	"net"
	"strings"
	"testing"
)

// Les Teeworlds en .exe disparaissent du panneau ; leurs modèles servent à Teeworlds web, leurs zips restent reconnus.
func TestRetired(t *testing.T) {
	a := testApp(t)
	a.store.edit(func(c *Config) error {
		c.Installs = map[string][]string{"teeworldsae": {"/x"}, "teeworlds": {"/y"}, "stk": {"/z"}}
		c.Servers = []*Server{{ID: "a", Game: "teeworldsae"}, {ID: "b", Game: "teeworlds"}, {ID: "c", Game: "stk"}, {ID: "d", Game: "teeworldsae"}}
		c.Templates = []*Template{{ID: "m", Name: "CTF", Game: "teeworldsae"}, {ID: "n", Name: "vieux", Game: "teeworlds"}}
		return nil
	})
	a.lv("d").Run = &Run{} // encore lancé
	for range 2 {
		a.dropRetired()
	}
	c := &a.store.c
	if len(c.Servers) != 2 || c.Servers[0].ID != "c" || c.Servers[1].ID != "d" || len(c.Installs["teeworlds"]) != 0 || len(c.Installs["stk"]) != 1 {
		t.Fatal(c.Servers, c.Installs)
	}
	if len(c.Templates) != 1 || c.Templates[0].Game != twGame {
		t.Fatal(c.Templates)
	}
	if a.games["teeworldsae"] == nil || strings.Contains(strings.Join(a.order, " ")+" ", "teeworldsae ") {
		t.Fatal(a.order)
	}
	if err := a.launch("d", &Live{}, false); err == nil || !strings.Contains(err.Error(), "navigateur") {
		t.Fatal(err)
	}
	if v := a.views(true, ""); len(v) != 2 {
		t.Fatal(v)
	}
	a.lv("d").Run = nil
	if v := a.views(true, ""); len(v) != 1 {
		t.Fatal(v)
	}
}

// Le port de la console interne encore pris n'empêche plus de relancer la partie.
func TestFreeConsole(t *testing.T) {
	a := testApp(t)
	l, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	n := l.Addr().(*net.TCPAddr).Port
	s := &Server{ID: "a", Game: twGame, Ports: map[string]int{"econport": n}}
	a.freeConsole(s, a.games[twGame], "127.0.0.1")
	if p := s.Ports["econport"]; p == n || !portFree(p, "tcp", "127.0.0.1") {
		t.Fatal(p, n)
	}
	was := s.Ports["econport"]
	if a.freeConsole(s, a.games[twGame], "127.0.0.1"); s.Ports["econport"] != was {
		t.Fatal("port changé sans raison")
	}
}

// Mode, classes et cartes : appliqués pendant la partie, sans redémarrage.
func TestLiveSettings(t *testing.T) {
	g := testApp(t).games[twGame]
	v := map[string]any{"map": "dm1", "maps": []string{"dm2", "dm1", "ctf1"}, "v": "ctf"}
	if c, err := render(g.setting("mode").Live, v); err != nil || c != "sv_gametype ctf" || !g.setting("mode").Reload || g.Cmd.Reload == "" {
		t.Fatal(c, err)
	}
	for i := range g.Settings {
		if st := g.Settings[i]; st.Live == "" && st.Key != "cfg" {
			t.Error("demande un redémarrage :", st.Key)
		}
	}
	if c, err := render(g.setting("maps").Live, v); err != nil || c != `sv_maprotation "dm1 dm2 ctf1 "` {
		t.Error(c, err)
	}
}
