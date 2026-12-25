package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"serveurs-annoeulan/query"
)

// Modèles et serveurs des matchs : sur le PC serveur seulement ; un match déjà lancé garde son serveur.
func TestTemplatesAndMatch(t *testing.T) {
	a := testApp(t)
	h := a.routes()
	_, _, me := do(h, call{method: "POST", path: "/api/setup", body: `{"code":"bon-code"}`})
	dir := t.TempDir()
	for _, f := range []string{"baseq3/pak0.pk3", "ioq3ded.exe"} {
		os.MkdirAll(filepath.Dir(filepath.Join(dir, f)), 0o755)
		os.WriteFile(filepath.Join(dir, f), nil, 0o755)
	}
	do(h, call{method: "POST", path: "/api/local/install", cookie: me, body: `{"game":"quake3","dir":"` + dir + `"}`})
	if c, b, _ := do(h, call{method: "POST", path: "/api/servers", cookie: me, body: `{"game":"quake3","install":"` + dir + `","settings":{"name":"Base"}}`}); c != 200 {
		t.Fatal(b)
	}
	id := a.store.c.Servers[0].ID
	const far = "192.168.1.50"
	for _, p := range []string{"/api/local/templates", "/api/local/match", "/api/local/match/end"} {
		if c, _, _ := do(h, call{method: "POST", path: p, ip: far, cookie: me, body: `{}`}); c != 403 {
			t.Error(p, "depuis un autre PC :", c)
		}
	}
	if c, _, _ := do(h, call{method: "POST", path: "/api/local/templates", cookie: me, body: `{"name":"Duel","server":"nope"}`}); c != 404 {
		t.Error("modèle d'un serveur inconnu :", c)
	}
	c, b, _ := do(h, call{method: "POST", path: "/api/local/templates", cookie: me, body: `{"name":" Duel ","server":"` + id + `"}`})
	var tp Template
	if json.Unmarshal([]byte(b), &tp); c != 200 || tp.Name != "Duel" || tp.Game != "quake3" {
		t.Fatal(c, b)
	}
	do(h, call{method: "POST", path: "/api/local/templates", cookie: me, body: `{"name":"duel","server":"` + id + `"}`})
	if l := a.templates(); len(l) != 1 {
		t.Fatal("même nom : un seul modèle attendu", len(l))
	}
	if _, b, _ := do(h, call{method: "GET", path: "/api/templates", ip: far, cookie: me}); !strings.Contains(b, `"duel"`) {
		t.Error("liste des modèles :", b)
	}
	for _, x := range []string{`"tag":"x y"`, `"tag":"tournoi-a-0-0","template":"nope"`} {
		if c, _, _ := do(h, call{method: "POST", path: "/api/local/match", cookie: me, body: `{` + x + `}`}); c != 400 && c != 404 {
			t.Error(x, c)
		}
	}
	// le serveur du match se crée avec le nom donné (le lancement échoue ici : programme vide)
	do(h, call{method: "POST", path: "/api/local/match", cookie: me, body: `{"template":"` + tp.ID + `","tag":"tournoi-ab-0-1","name":"Finale : A contre B"}`})
	s := a.byTag("tournoi-ab-0-1")
	if s == nil || s.Settings["name"] != "Finale : A contre B" || s.Ports["port"] == 0 {
		t.Fatalf("serveur du match : %+v", s)
	}
	do(h, call{method: "POST", path: "/api/local/match", cookie: me, body: `{"template":"` + tp.ID + `","tag":"tournoi-ab-0-1","name":"Finale : A contre C"}`})
	if n := len(a.servers()); n != 2 || a.byTag("tournoi-ab-0-1").Settings["name"] != "Finale : A contre C" {
		t.Error("relancer le match doit reprendre son serveur", n)
	}
	// une modification depuis l'interface garde l'étiquette du match
	do(h, call{method: "POST", path: "/api/servers/" + s.ID, cookie: me, body: `{"install":"` + dir + `","settings":{"name":"X"},"tag":""}`})
	if a.byTag("tournoi-ab-0-1") == nil {
		t.Error("étiquette perdue")
	}
	if c, _, _ := do(h, call{method: "DELETE", path: "/api/local/templates/" + tp.ID, cookie: me}); c != 200 || len(a.templates()) != 0 {
		t.Error("suppression du modèle", c)
	}
}

func TestBroadcastAndTeam(t *testing.T) {
	a := testApp(t)
	h := a.routes()
	_, _, me := do(h, call{method: "POST", path: "/api/setup", body: `{"code":"bon-code"}`})
	if c, _, _ := do(h, call{method: "POST", path: "/api/broadcast", cookie: me, body: `{"value":"  "}`}); c != 400 {
		t.Error("message vide accepté", c)
	}
	if c, b, _ := do(h, call{method: "POST", path: "/api/broadcast", cookie: me, body: `{"value":"Le tournoi commence"}`}); c != 200 || !strings.Contains(b, `"sent":0`) {
		t.Error(c, b)
	}
	g := a.games["teeworldsae"]
	if g.Cmd.Broadcast == "" || g.Cmd.Team == "" {
		t.Fatal("Teeworlds sans broadcast / set_team")
	}
	if c, err := render(g.Cmd.Team, map[string]any{"id": 3, "team": -1}); err != nil || c != "set_team 3 -1" {
		t.Error(c, err)
	}
	if c, err := render(g.Cmd.Slay, map[string]any{"v": "5"}); err != nil || c != "ae_kill 5" {
		t.Error("tuer :", c, err)
	}
	if a.games["teeworlds"].Cmd.Slay != "" {
		t.Error("le Teeworlds d'origine n'a pas ae_kill")
	}
}

func TestBeaconVersion(t *testing.T) {
	if r := beaconAnswer([]byte("AELAN?"), false, 7); string(r) != "AELAN1 host=0 tw=7" {
		t.Errorf("%q", r)
	}
	a := testApp(t)
	d1, d2 := t.TempDir(), t.TempDir()
	for i, d := range []string{d1, d2} {
		os.MkdirAll(filepath.Join(d, "data"), 0o755)
		os.WriteFile(filepath.Join(d, "data", "annoeulan-version.txt"), []byte([]string{"3\r\n", "\ufeff12"}[i]), 0o644)
	}
	a.store.edit(func(c *Config) error { c.Installs = map[string][]string{"teeworldsae": {d1, d2}}; return nil })
	twCache.at = twCache.at.AddDate(-1, 0, 0)
	if v := a.twBuild(); v != 12 {
		t.Error("version", v)
	}
}

func TestScanResult(t *testing.T) {
	a := testApp(t)
	log := filepath.Join(t.TempDir(), "x.log")
	os.WriteFile(log, []byte("[2026][ae]: ae_result begin teams=1 red=3 blue=1\n[2026][ae]: ae_result player team=0 score=12 name=Léo le grand\n[2026][ae]: ae_result player team=1 score=4 name=Max\n[2026][ae]: ae_result en"), 0o644)
	l, r := &Live{}, &Run{Log: log}
	a.scanResult(l, r)
	if l.Res == nil || l.Res.Final != nil || l.Res.pending == nil {
		t.Fatal("ligne incomplète : pas encore de résultat")
	}
	f, _ := os.OpenFile(log, os.O_APPEND|os.O_WRONLY, 0)
	f.WriteString("d\r\n")
	f.Close()
	a.scanResult(l, r)
	fin := l.Res.Final
	if fin == nil || !fin.Teams || fin.Red != 3 || fin.Blue != 1 || len(fin.Players) != 2 || fin.Players[0].Name != "Léo le grand" || fin.Players[1].Team != 1 {
		t.Fatalf("%+v", fin)
	}
	a.scanResult(l, r) // rien de nouveau : même résultat
	if l.Res.Final != fin {
		t.Error("résultat relu")
	}
}

func TestPlaying(t *testing.T) {
	a := testApp(t)
	h := a.routes()
	a.store.edit(func(c *Config) error {
		c.Servers = append(c.Servers, &Server{ID: "s1", Game: "teeworldsae", Settings: map[string]any{"name": "Coupe"}})
		return nil
	})
	a.mu.Lock()
	a.lv("s1").Run = &Run{}
	a.lv("s1").Info = &query.Info{List: []query.Player{{Name: "Léo"}, {Name: "bot", Bot: true}, {Name: " "}}}
	a.mu.Unlock()
	if c, _, _ := do(h, call{method: "GET", path: "/api/local/playing", ip: "192.168.1.50"}); c == 200 {
		t.Error("depuis un autre PC :", c)
	}
	_, b, _ := do(h, call{method: "GET", path: "/api/local/playing"})
	if !strings.Contains(b, `"players":["Léo"]`) || !strings.Contains(b, `"server":"Coupe"`) {
		t.Error(b)
	}
}
