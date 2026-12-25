package main

import (
	"archive/zip"
	"bytes"
	"context"
	"encoding/json"
	"net/http/httptest"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"testing"
	"time"
)

func shareApp(t *testing.T) *App {
	d := filepath.Join(t.TempDir(), "donnees")
	os.MkdirAll(d, 0o755)
	st, err := openStore(d)
	if err != nil {
		t.Fatal(err)
	}
	a := &App{store: st, live: map[string]*Live{}, port: 8090, games: map[string]*Game{}}
	a.mon = newMonitor(a)
	return a
}

func makeZip(t *testing.T, names ...string) []byte {
	var b bytes.Buffer
	z := zip.NewWriter(&b)
	for _, n := range names {
		w, err := z.Create(n)
		if err != nil {
			t.Fatal(err)
		}
		w.Write(bytes.Repeat([]byte(n), 5000))
	}
	z.Close()
	return b.Bytes()
}

func waitPrep(t *testing.T, a *App) {
	for range 200 {
		a.prep.mu.Lock()
		on := a.prep.running
		a.prep.mu.Unlock()
		if !on {
			return
		}
		time.Sleep(20 * time.Millisecond)
	}
	t.Fatal("préparation sans fin")
}

func testGame(a *App, id string, marker, reject []string) *Game {
	g := &Game{ID: id, Name: id, Kind: "dedicated", Exe: []string{"System/Serveur*.exe"}, Linux: []string{"System/Serveur*.exe"}, Marker: marker, Reject: reject}
	a.games[id], a.order = g, append(a.order, id)
	return g
}

func TestPrepareFromZip(t *testing.T) {
	a := shareApp(t)
	g := testGame(a, "x", []string{"Data/a.txt"}, []string{"Data/mod.txt"})
	testGame(a, "autre", []string{"Data/absent.txt"}, nil)
	dir := a.shareDir()
	os.MkdirAll(dir, 0o755)
	p := filepath.Join(dir, "Mon jeu.ZIP")
	write := func(names ...string) {
		os.WriteFile(p, makeZip(t, names...), 0o644)
		os.Chtimes(p, time.Now(), time.Now().Add(time.Duration(len(names))*time.Hour))
	}
	for _, bad := range [][]string{{"System/Serveur1.exe"}, {"a/b/c/d/System/Serveur1.exe", "a/b/c/d/Data/a.txt"}, {"jeu/System/Serveur1.exe", "Data/a.txt"}, {"System/Serveur1.exe", "Data/a.txt", "Data/mod.txt", "1", "2"}} {
		write(bad...)
		if l := a.zipList(); len(l) != 0 {
			t.Error("reconnu à tort", bad, l)
		}
	}
	write("jeu/System/Serveur1.exe", "../dehors.txt", "/abs.txt", "jeu/Data/a.txt", "jeu/", "x")
	l := a.zipList()
	if len(l["x"]) != 1 || len(l["autre"]) != 0 || a.shareList()[0].Game != "x" {
		t.Fatal(l, a.shareList())
	}
	if err := a.prepare([]job{{"x", p}}); err != nil {
		t.Fatal(err)
	}
	if a.prepare([]job{{"x", p}}) == nil {
		t.Error("deux préparations en même temps")
	}
	waitPrep(t, a)
	if len(a.prep.errs) > 0 || !a.installed()["x"] || g.findExe(a.store.c.Installs["x"][0]) == "" {
		t.Fatal(a.prep.errs, a.store.c.Installs)
	}
	if exists(filepath.Join(dir, "serveurs", "dehors.txt")) || exists(filepath.Join(dir, "dehors.txt")) {
		t.Error("fichier écrit hors du dossier")
	}
}

func TestPrepareRefusesBadZips(t *testing.T) {
	a := shareApp(t)
	g := testGame(a, "x", nil, nil)
	d := t.TempDir()
	good := makeZip(t, "System/Serveur1.exe")
	try := func(name string, b []byte) string {
		p := filepath.Join(d, name)
		os.WriteFile(p, b, 0o644)
		err := a.unpack(context.Background(), g, p, filepath.Join(d, "out", name))
		if err == nil || exists(filepath.Join(d, "out", name)) || exists(filepath.Join(d, "out", name+".part")) {
			t.Error(name, err)
			return ""
		}
		return err.Error()
	}
	try("coupe.zip", good[:len(good)/2])
	lock := bytes.Clone(good)
	i := bytes.LastIndex(lock, []byte("PK\x01\x02"))
	lock[i+8] |= 1
	if m := try("code.zip", lock); !strings.Contains(m, "mot de passe") {
		t.Error(m)
	}
	d64 := bytes.Clone(good)
	d64[i+10] = 9
	if m := try("d64.zip", d64); !strings.Contains(m, "compression") {
		t.Error(m)
	}
	try("vide.zip", makeZip(t, "autre.txt"))
}

func TestScanFindsZips(t *testing.T) {
	a := shareApp(t)
	testGame(a, "x", nil, nil)
	d := t.TempDir()
	os.MkdirAll(filepath.Join(d, "jeux", "deja", "System"), 0o755)
	os.WriteFile(filepath.Join(d, "jeux", "deja", "System", "Serveur2.exe"), nil, 0o644)
	os.WriteFile(filepath.Join(d, "jeux", "x.zip"), makeZip(t, "System/Serveur1.exe"), 0o644)
	a.store.c.Zips = []string{filepath.Join(d, "disparu.zip")}
	a.startScan([]string{d})
	for range 100 {
		a.scan.mu.Lock()
		done := a.scan.done
		a.scan.mu.Unlock()
		if done {
			break
		}
		time.Sleep(20 * time.Millisecond)
	}
	if len(a.store.c.Zips) != 1 || len(a.store.c.Installs["x"]) != 1 || len(a.zipList()["x"]) != 1 {
		t.Error(a.store.c.Zips, a.store.c.Installs)
	}
}

// Le programme ne contacte jamais internet : aucune adresse et aucun client web hors de ce PC.
func TestNoInternet(t *testing.T) {
	l, _ := filepath.Glob("*.go")
	q, _ := filepath.Glob("query/*.go")
	w, _ := filepath.Glob("web/*.*")
	for _, f := range slices.Concat(l, q, w) {
		if strings.HasSuffix(f, "_test.go") || strings.HasSuffix(f, ".ico") || strings.HasSuffix(f, ".png") {
			continue
		}
		b, _ := os.ReadFile(f)
		for _, m := range regexp.MustCompile(`https?://[^\s"'<>`+"`"+`]*|http\.(Get|Post|DefaultClient)\b|\bclient_download\b`).FindAllString(string(b), -1) {
			if !regexp.MustCompile(`^http://(localhost|127\.0\.0\.1|\$\{|%s|192\.168\.|169\.254\.|"?$)|^http://www\.w3\.org/`).MatchString(m) {
				t.Error(f, m)
			}
		}
	}
}

func TestShareServesOnlyItsFiles(t *testing.T) {
	a := shareApp(t)
	dir := a.shareDir()
	os.MkdirAll(filepath.Join(dir, "sous"), 0o755)
	os.WriteFile(filepath.Join(dir, "Été & carte.zip"), []byte("0123456789"), 0o644)
	os.WriteFile(filepath.Join(dir, "sous", "x.txt"), []byte("x"), 0o644)
	os.WriteFile(filepath.Join(dir, "a.zip.part"), []byte("x"), 0o644)
	os.Symlink(filepath.Join(a.store.dir, "config.json"), filepath.Join(dir, "lien.json"))
	if l := a.shareList(); len(l) != 1 {
		t.Fatal(l)
	}
	h := a.routes()
	get := func(p, rng string) *httptest.ResponseRecorder {
		r := httptest.NewRequest("GET", "http://192.168.1.5:8090/telecharger/"+p, nil)
		r.RemoteAddr = "192.168.1.20:5000"
		if rng != "" {
			r.Header.Set("Range", rng)
		}
		w := httptest.NewRecorder()
		h.ServeHTTP(w, r)
		return w
	}
	if w := get("%C3%89t%C3%A9%20&%20carte.zip", "bytes=4-6"); w.Code != 206 || w.Body.String() != "456" || !strings.HasPrefix(w.Header().Get("Content-Disposition"), "attachment") {
		t.Error(w.Code, w.Body, w.Header())
	}
	for _, p := range []string{"..%2Fdonnees%2Fconfig.json", "..%5Cdonnees%5Cconfig.json", "lien.json", "a.zip.part", "sous%2Fx.txt", "sous"} {
		if w := get(p, ""); w.Code == 200 {
			t.Error(p, w.Code)
		}
	}
}

func TestJoinSite(t *testing.T) {
	a := shareApp(t)
	www := filepath.Join(t.TempDir(), "www")
	la := filepath.Join(www, "lan-admin")
	os.MkdirAll(filepath.Join(la, "data"), 0o755)
	if a.joinSite(www) == nil || a.siteDir() != "" {
		t.Error("relié sans panneau LAN")
	}
	os.WriteFile(filepath.Join(la, "data", "config.json.php"), []byte(phpGuard+`{"default_site":"annoeulan-mods"}`), 0o644)
	os.WriteFile(filepath.Join(la, "index.php"), []byte("x"), 0o644)
	if err := a.joinSite(www); err != nil || !a.defaultSite() {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(filepath.Join(la, "data", "serveurs.json.php"))
	if !strings.HasPrefix(string(b), phpGuard) || !strings.Contains(string(b), `"port":8090`) || !exists(filepath.Join(la, "data", ".htaccess")) {
		t.Error(string(b))
	}
	// un zip trouvé par lan-admin sert aussi ici
	testGame(a, "x", nil, nil)
	p := filepath.Join(t.TempDir(), "x.zip")
	os.WriteFile(p, makeZip(t, "System/Serveur1.exe"), 0o644)
	j, _ := json.Marshal(map[string]any{"games": map[string]any{"lan-x": map[string]any{"path": p}, "lan-y": map[string]any{"ignored": true}}})
	os.WriteFile(filepath.Join(la, "data", "jeux.json.php"), append([]byte(phpGuard), j...), 0o644)
	if l := a.zipList(); len(l["x"]) != 1 {
		t.Error(l)
	}
}

// Teeworlds se joue dans le navigateur : aucun de ses zips n'est proposé aux joueurs.
func TestTeeworldsKept(t *testing.T) {
	a := testApp(t)
	dir := t.TempDir()
	a.store.edit(func(c *Config) error { c.Share = dir; return nil })
	for _, n := range []string{"Teeworlds-AnnoeuLan-windows.zip", "autre.zip"} {
		os.WriteFile(filepath.Join(dir, n), []byte("x"), 0o644)
	}
	if l := a.playerFiles(); len(l) != 1 || l[0].Name != "autre.zip" || len(a.shareList()) != 2 {
		t.Fatal(l)
	}
	h := a.routes()
	for n, want := range map[string]int{"Teeworlds-AnnoeuLan-windows.zip": 404, "autre.zip": 200} {
		if c, _, _ := do(h, call{method: "GET", path: "/telecharger/" + n, ip: "192.168.0.10"}); c != want {
			t.Error(n, c)
		}
	}
}
