package main

import (
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"serveurs-annoeulan/query"
)

func testApp(t *testing.T) *App {
	t.Helper()
	st, err := openStore(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	a := &App{store: st, live: map[string]*Live{}, hosted: map[string]*query.Info{}, quit: make(chan struct{}), port: 8090, fails: map[string]*failCount{}}
	a.games, a.order, a.gerrs = loadGames("")
	if len(a.gerrs) > 0 {
		t.Fatal(a.gerrs)
	}
	a.mon = newMonitor(a)
	return a
}

type call struct{ method, path, body, ip, host, origin, cookie, header string }

func do(h http.Handler, c call) (int, string, string) {
	r := httptest.NewRequest(c.method, c.path, strings.NewReader(c.body))
	r.RemoteAddr = c.ip + ":5000"
	if c.ip == "" {
		r.RemoteAddr = "127.0.0.1:5000"
	}
	if r.Host = c.host; c.host == "" {
		r.Host = "169.254.1.10:8090"
	}
	if c.header == "" {
		r.Header.Set("X-AnnoeuLan", "1")
	}
	if c.origin != "" {
		r.Header.Set("Origin", c.origin)
	}
	if c.cookie != "" {
		r.Header.Set("Cookie", c.cookie)
	}
	w := httptest.NewRecorder()
	h.ServeHTTP(w, r)
	b, _ := io.ReadAll(w.Body)
	ck := ""
	if l := w.Result().Cookies(); len(l) > 0 {
		ck = l[0].Name + "=" + l[0].Value
	}
	return w.Code, string(b), ck
}

func TestAccess(t *testing.T) {
	a := testApp(t)
	h := a.routes()
	want := func(code int, c call) (string, string) {
		t.Helper()
		got, b, ck := do(h, c)
		if got != code {
			t.Errorf("%+v : %d au lieu de %d (%s)", c, got, code, b)
		}
		return b, ck
	}
	const far = "192.168.1.50"
	want(403, call{method: "POST", path: "/api/setup", body: `{"code":"pirate99"}`, ip: far}) // premier réglage : PC serveur
	want(400, call{method: "POST", path: "/api/setup", body: `{"code":"abc"}`})
	_, me := want(200, call{method: "POST", path: "/api/setup", body: `{"code":"bon-code"}`})
	want(403, call{method: "POST", path: "/api/setup", body: `{"code":"autre-code"}`})
	want(403, call{method: "GET", path: "/", ip: "8.8.8.8"})                     // internet
	want(421, call{method: "GET", path: "/", host: "pirate.example"})            // nom détourné
	want(200, call{method: "GET", path: "/", ip: far, host: "localhost:8090"})   // page
	want(404, call{method: "GET", path: "/config.json"})                         // hors du site
	want(401, call{method: "GET", path: "/api/state", ip: far})                  // sans code
	want(401, call{method: "GET", path: "/api/state", ip: far, cookie: me[:20]}) // faux cookie
	want(200, call{method: "GET", path: "/api/state", ip: far, cookie: me})
	want(403, call{method: "POST", path: "/api/message", body: `{}`, cookie: me, header: "non"})
	want(403, call{method: "POST", path: "/api/message", body: `{}`, cookie: me, origin: "http://pirate.example"})
	want(200, call{method: "POST", path: "/api/message", body: `{"message":"salut"}`, cookie: me, origin: "http://169.254.1.10:8090"})
	for _, p := range []string{"install", "scan", "prepare", "settings", "code", "firewall", "open", "quit"} {
		want(403, call{method: "POST", path: "/api/local/" + p, body: `{}`, ip: far, cookie: me})
		want(401, call{method: "POST", path: "/api/local/" + p, body: `{}`, ip: far})
	}
	want(403, call{method: "GET", path: "/api/local/folders?path=/etc", ip: far, cookie: me})
	want(403, call{method: "GET", path: "/api/local/perf", ip: far, cookie: me}) // performances : PC serveur seulement
	want(200, call{method: "GET", path: "/api/local/perf"})
	want(200, call{method: "GET", path: "/api/local/perf"}) // deuxième lecture : mesures du cache
	for range 5 {
		want(403, call{method: "POST", path: "/api/login", body: `{"code":"faux"}`, ip: far})
	}
	want(429, call{method: "POST", path: "/api/login", body: `{"code":"bon-code"}`, ip: far})
	want(200, call{method: "POST", path: "/api/login", body: `{"code":"bon-code"}`, ip: "192.168.1.51"})
	if b, _ := os.ReadFile(filepath.Join(a.store.dir, "config.json")); strings.Contains(string(b), "bon-code") || strings.Contains(string(b), me[len(cookieName)+1:]) {
		t.Error("code ou cookie enregistré en clair")
	}
	want(200, call{method: "POST", path: "/api/logout", cookie: me})
	want(401, call{method: "GET", path: "/api/state", ip: far, cookie: me})
	// sur le PC serveur lui-même (panneau LAN) : pas de code à taper
	want(200, call{method: "GET", path: "/api/state"})
	r := httptest.NewRequest("GET", "/", nil)
	r.RemoteAddr, r.Host = "127.0.0.1:5000", "localhost:8090"
	w := httptest.NewRecorder()
	h.ServeHTTP(w, r)
	if csp := w.Header().Get("Content-Security-Policy"); !strings.Contains(csp, "frame-ancestors 'self' http://localhost:*") || w.Header().Get("X-Frame-Options") != "" {
		t.Error("la page doit pouvoir s'afficher dans le panneau LAN (localhost) et seulement là :", csp)
	}
}

func TestRemoteCannotChooseProgram(t *testing.T) {
	a := testApp(t)
	h := a.routes()
	_, _, me := do(h, call{method: "POST", path: "/api/setup", body: `{"code":"bon-code"}`})
	dir := t.TempDir()
	for _, f := range []string{"baseq3/pak0.pk3", "ioq3ded.exe"} {
		os.MkdirAll(filepath.Dir(filepath.Join(dir, f)), 0o755)
		os.WriteFile(filepath.Join(dir, f), nil, 0o755)
	}
	path := "/api/servers"
	post := func(ip, extra string) (int, string) {
		c, b, _ := do(h, call{method: "POST", path: path, ip: ip, cookie: me, body: `{"game":"quake3","install":"` + dir + `",` + extra + `}`})
		return c, b
	}
	if c, _ := post("127.0.0.1", `"settings":{}`); c != 400 {
		t.Error("dossier non déclaré accepté")
	}
	if c, b, _ := do(h, call{method: "POST", path: "/api/local/install", cookie: me, body: `{"game":"quake3","dir":"` + dir + `"}`}); c != 200 {
		t.Fatal(b)
	}
	const far = "192.168.1.50"
	// un serveur se crée et se lance depuis le PC serveur seulement
	if c, b := post(far, `"settings":{}`); c != 403 {
		t.Error("création depuis un autre PC :", c, b)
	}
	if c, b := post("127.0.0.1", `"settings":{}`); c != 200 {
		t.Fatal(c, b)
	}
	id := a.store.c.Servers[0].ID
	path += "/" + id
	for _, x := range []string{"start", "restart"} {
		if c, b, _ := do(h, call{method: "POST", path: "/api/servers/" + id + "/" + x, ip: far, cookie: me}); c != 403 {
			t.Error(x, "depuis un autre PC :", c, b)
		}
	}
	if c, _, _ := do(h, call{method: "DELETE", path: "/api/servers/" + id, ip: far, cookie: me}); c == 200 {
		t.Error("suppression depuis un autre PC")
	}
	for _, x := range []string{`"args":"+exec x"`, `"settings":{"cfg":"exec x"}`} {
		if c, b := post(far, x); c != 403 {
			t.Error(x, c, b)
		}
	}
	for _, x := range []string{`"settings":{"map":"q3dm1; quit"}`, `"settings":{"map":"../../x"}`, `"settings":{"password":"a\"b"}`, `"settings":{"mode":"99"}`, `"settings":{"max":999}`, `"ports":{"port":80}`} {
		if c, b := post(far, x); c != 400 {
			t.Error(x, c, b)
		}
	}
	if c, b := post(far, `"settings":{"name":"A\"; quit\nrcon x"}`); c != 200 {
		t.Error(c, b)
	}
	if n := a.store.c.Servers[0].Settings["name"]; n != "A quitrcon x" {
		t.Errorf("nom : %q", n)
	}
	if c, b, _ := do(h, call{method: "GET", path: "/api/servers/" + a.store.c.Servers[0].ID, cookie: me}); c != 200 || strings.Contains(b, a.store.c.Servers[0].Secret) {
		t.Error("mot de passe interne visible")
	}
}

func TestMergeINI(t *testing.T) {
	old := "; note\r\n[A]\r\nx=1\r\nMaps[0]=vieux\r\nMaps[1]=vieux\r\nautre=garde\r\n\r\n[B]\r\ny=2\r\n"
	got := string(mergeINI([]byte(old), "[a]\nX=5\nMaps[0]=neuf\nnouv=1\n[C]\nz=3\n", []string{"Maps["}, false))
	want := "; note\r\n[A]\r\nX=5\r\nautre=garde\r\nMaps[0]=neuf\r\nnouv=1\r\n\r\n[B]\r\ny=2\r\n\r\n[C]\r\nz=3\r\n"
	if got != want {
		t.Errorf("%q", got)
	}
	if again := string(mergeINI([]byte(got), "[a]\nX=5\nMaps[0]=neuf\nnouv=1\n[C]\nz=3\n", []string{"Maps["}, false)); strings.Count(again, "neuf") != 1 || len(again) != len(got) {
		t.Errorf("deuxième passage : %q", again)
	}
	if p := string(mergeINI([]byte("#c\nmotd=a\nautre=b\n"), "motd=é\nport=1\n", nil, true)); p != "#c\nmotd=\\u00e9\nautre=b\nport=1\n" {
		t.Errorf("%q", p)
	}
	u := []byte{0xff, 0xfe, '[', 0, 'A', 0, ']', 0, '\r', 0, '\n', 0}
	if g := mergeINI(u, "[A]\nk=v\n", nil, false); g[0] != 0xff || len(g) != 2+2*len("[A]\r\nk=v\r\n") {
		t.Errorf("UTF-16 : %v", g)
	}
}

func TestXMLSet(t *testing.T) {
	doc := "<a><!-- <n>x</n> --><l><n>1</n></l><l><n></n></l></a>"
	got, err := xmlSet(doc, "a/l[2]/n", "é<&")
	if err != nil || got != "<a><!-- <n>x</n> --><l><n>1</n></l><l><n>é&lt;&amp;</n></l></a>" {
		t.Error(got, err)
	}
	if _, err = xmlSet(doc, "a/z", ""); err == nil {
		t.Error("élément absent accepté")
	}
}

// Chaque fiche doit produire une ligne de commande et des fichiers complets.
func TestSheets(t *testing.T) {
	a := testApp(t)
	var out strings.Builder
	for _, id := range a.order {
		g := a.games[id]
		if g.Kind != "dedicated" {
			continue
		}
		s := &Server{ID: "x", Secret: "SECRETSECRET", Settings: map[string]any{"password": "mdp", "name": "Été"}, Ports: map[string]int{}}
		if m := g.maps(""); len(m) > 1 && g.setting("maps") != nil {
			s.Settings["maps"] = m[:2]
		}
		for i := range g.Settings {
			st := &g.Settings[i]
			if _, err := st.normalize(st.zero(), nil); err != nil {
				t.Errorf("%s, valeur de départ : %v", id, err)
			}
		}
		v := g.vars(s, "/jeu", "/jeu/x/serveur.exe", "/d", "169.254.1.10")
		out.WriteString("\n=== " + id + "\n")
		for _, x := range g.Args {
			r, err := render(x, v)
			if err != nil {
				t.Error(id, err)
			}
			if r != "" {
				out.WriteString(strings.ReplaceAll(r, "\n", " ") + " ")
			}
		}
		for _, f := range g.Files {
			p, _ := render(f.Path, v)
			r, err := render(f.Text, v)
			if err != nil {
				t.Error(id, err)
			}
			if strings.Contains(r, "<no value>") || strings.Contains(r, "%!") {
				t.Errorf("%s : valeur manquante dans %s", id, p)
			}
			out.WriteString("\n--- " + p + "\n" + r)
		}
	}
	if f := os.Getenv("FICHES"); f != "" {
		os.WriteFile(f, []byte(out.String()), 0o644)
	}
}

func TestStoreRecovers(t *testing.T) {
	d := t.TempDir()
	s, _ := openStore(d)
	s.edit(func(c *Config) error { c.Title = "un"; return nil })
	s.edit(func(c *Config) error { c.Title = "deux"; return nil })
	os.WriteFile(filepath.Join(d, "config.json"), []byte("{cassé"), 0o644)
	if s, err := openStore(d); err != nil || s.c.Title != "un" {
		t.Error(err, s.c.Title)
	}
	if err := s.edit(func(c *Config) error { c.Title = "trois"; return bad("non") }); err == nil || s.c.Title != "deux" {
		t.Error("modification refusée gardée", s.c.Title)
	}
}

func TestCustomSheet(t *testing.T) {
	d := t.TempDir()
	os.WriteFile(filepath.Join(d, "a.json"), []byte("\xef\xbb\xbf"+`{"id":"monjeu","name":"Mon jeu","kind":"dedicated","exe":["serveur.exe"],"ports":[{"key":"port","label":"Port","default":4000,"proto":"udp"}],"args":["-port","{{.port}}"]}`), 0o644)
	os.WriteFile(filepath.Join(d, "b.json"), []byte(`{"id":"casse","name":"Cassé","kind":"dedicated","exe":["x"],"ports":[{"key":"port","label":"Port","default":1}],"args":["{{.inconnu}}"]}`), 0o644)
	os.WriteFile(filepath.Join(d, "c.json"), []byte(`{oups`), 0o644)
	g, _, errs := loadGames(d)
	if g["monjeu"] == nil || !g["monjeu"].Custom || g["casse"] != nil || len(errs) != 2 {
		t.Error(errs)
	}
}

func TestOwnPollHidden(t *testing.T) {
	in := "[2026 1][econ]: client accepted. cid=0 addr=x\n[2026 1][server]: cid=0 cmd='status'\n[2026 1][server]: id=0 addr=1 name='a' score=0\n[2026 1][chat]: 0:0:a: status\nRcon from 127.0.0.1: status\nRcon from 127.0.0.1: map x\n"
	if out := reOwnPoll.ReplaceAllString(in, ""); out != "[2026 1][chat]: 0:0:a: status\nRcon from 127.0.0.1: map x\n" {
		t.Errorf("%q", out)
	}
}

func TestBeaconAnswer(t *testing.T) {
	if r := beaconAnswer([]byte("AELAN?"), false, 0); string(r) != "AELAN1 host=0" {
		t.Errorf("%q", r)
	}
	if r := beaconAnswer([]byte("AELAN? 1"), true, 0); string(r) != "AELAN1 host=1" {
		t.Errorf("%q", r)
	}
	for _, q := range []string{"", "AELAN", "\xff\xff\xff\xffgie3", "AELAN1 host=1"} {
		if r := beaconAnswer([]byte(q), true, 3); r != nil {
			t.Errorf("%q : réponse inattendue %q", q, r)
		}
	}
}

// L'option se règle sur le PC serveur seulement, et la balise la donne aux jeux.
func TestPlayerHost(t *testing.T) {
	a := testApp(t)
	h := a.routes()
	_, _, me := do(h, call{method: "POST", path: "/api/setup", body: `{"code":"bon-code"}`})
	if a.playerHost() {
		t.Fatal("autorisé par défaut")
	}
	if c, _, _ := do(h, call{method: "POST", path: "/api/local/playerhost", ip: "192.168.1.50", cookie: me, body: `{"allow":true}`}); c == 200 || a.playerHost() {
		t.Fatal("réglé depuis un autre PC")
	}
	if c, b, _ := do(h, call{method: "POST", path: "/api/local/playerhost", cookie: me, body: `{"allow":true}`}); c != 200 || !a.playerHost() {
		t.Fatal(c, b)
	}
	if _, b, _ := do(h, call{method: "GET", path: "/api/state", cookie: me}); !strings.Contains(b, `"playerHost":true`) {
		t.Error("état sans playerHost")
	}
}
