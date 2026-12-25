package main

import (
	"errors"
	"os"
	"path/filepath"
	"testing"
)

// Un serveur se crée pour chaque jeu à serveur dédié, même absent, avec les réglages proposés tels quels.
func TestCreateWithoutGame(t *testing.T) {
	a := testApp(t)
	n := 0
	for _, id := range a.order {
		g := a.games[id]
		in := Server{Game: id, Public: true, Settings: map[string]any{}, Ports: a.freePorts(g, "")}
		for i := range g.Settings {
			in.Settings[g.Settings[i].Key] = g.Settings[i].zero()
		}
		if g.Maps != nil && len(g.maps("")) == 0 {
			t.Error(id, ": aucune carte proposée sans le jeu")
		}
		_, err := a.saveServer(in, "", true)
		if (err == nil) != (g.Kind == "dedicated") {
			t.Error(id, err)
		}
		if err == nil {
			n++
		}
	}
	if n < 30 {
		t.Fatal(n)
	}
	for _, s := range a.store.c.Servers {
		if err := a.start(s.ID, false); !errors.Is(err, errNoGame) || a.lv(s.ID).State != stStopped || a.lv(s.ID).Error != "" {
			t.Fatal(s.Game, err, a.lv(s.ID).State)
		}
	}
}

// Le jeu arrive sur le disque : le serveur en attente s'y relie. Il est déplacé : le serveur suit au démarrage.
func TestLinkGames(t *testing.T) {
	a := testApp(t)
	g := a.games["blobby"]
	r, err := a.saveServer(Server{Game: "blobby", Settings: map[string]any{}, Ports: a.freePorts(g, "")}, "", true)
	if err != nil {
		t.Fatal(err)
	}
	id := r.(map[string]any)["id"].(string)
	mk := func() string {
		d := t.TempDir()
		for _, n := range []string{"blobby-server", "blobby-server.exe"} {
			os.WriteFile(filepath.Join(d, n), []byte("x"), 0o755)
		}
		a.store.edit(func(c *Config) error { addInstall(c, "blobby", d); return nil })
		return d
	}
	a.linkGames()
	if a.store.get(id).Install != "" {
		t.Fatal("relié sans jeu")
	}
	one := mk()
	a.linkGames()
	if a.store.get(id).Install != one {
		t.Fatal(a.store.get(id).Install)
	}
	os.RemoveAll(one)
	if _, err := a.saveServer(*a.store.get(id), id, true); err != nil { // réglable même si le dossier a disparu
		t.Fatal(err)
	}
	two := mk()
	if s := a.gameDir(a.store.get(id), g); s == nil || s.Install != two {
		t.Fatal(s)
	}
	if _, err := a.saveServer(Server{Game: "blobby", Install: "/etc", Settings: map[string]any{}}, "", true); err == nil {
		t.Fatal("dossier inconnu accepté")
	}
}

func TestLastLine(t *testing.T) {
	f := filepath.Join(t.TempDir(), "x.log")
	os.WriteFile(f, []byte("ancien\nmot secret1234 ici\r\n\r\n"), 0o644)
	if l := lastLine(f, 7, "secret1234"); l != "mot •••••• ici" {
		t.Fatal(l)
	}
	if lastLine(f+"x", 0, "") != "" {
		t.Fatal()
	}
}
