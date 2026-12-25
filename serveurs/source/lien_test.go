package main

import (
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestLienPage(t *testing.T) {
	a := testApp(t)
	fakeNets(t, "Ethernet cable 192.168.50.1/24")
	h := a.lienHandler()
	get := func(path, host string) *httptest.ResponseRecorder {
		r := from("192.168.50.1", "192.168.50.7", path)
		r.Host = host
		w := httptest.NewRecorder()
		h.ServeHTTP(w, r)
		return w
	}
	if w := get("/", "192.168.50.1"); w.Code != 302 || w.Header().Get("Location") != "/teeworlds/" {
		t.Fatal(w.Code, w.Header())
	}
	if w := get("/teeworlds?partie=8305", "192.168.50.1"); w.Header().Get("Location") != "/teeworlds/?partie=8305" {
		t.Fatal(w.Header())
	}
	w := get("/teeworlds/", "192.168.50.1")
	if b := w.Body.String(); w.Code != 200 || strings.Contains(b, "<?") || !strings.HasPrefix(b, "<!DOCTYPE html>") || !strings.Contains(b, `"host":"192.168.50.1"`) {
		t.Fatal(w.Code, b)
	}
	if w := get("/teeworlds/", "pirate.example"); w.Code != 403 {
		t.Fatal("nom étranger accepté")
	}
	if w := get("/../config.json", "192.168.50.1"); w.Code != 404 {
		t.Fatal(w.Code)
	}
	r := from("192.168.50.1", "8.8.8.8", "/teeworlds/")
	r.Host = "192.168.50.1"
	x := httptest.NewRecorder()
	if h.ServeHTTP(x, r); x.Code != 403 {
		t.Fatal("ouvert à internet")
	}
}

func TestPutLien(t *testing.T) {
	www := filepath.Join(t.TempDir(), "wamp64", "www")
	f := filepath.Join(www, "teeworlds", "index.php")
	os.MkdirAll(www, 0o755)
	if err := putLien(www); err != nil || !exists(f) {
		t.Fatal(err)
	}
	put := func(s string) { os.WriteFile(f, []byte(s), 0o644) }
	is := func() string { b, _ := os.ReadFile(f); return string(b) }
	if put("<?php // teeworldsweb, ancienne page"); putLien(www) != nil || is() != lienPHP {
		t.Fatal("ancienne page gardée")
	}
	if n := "<?php /* tw-lien 99 teeworldsweb */"; true {
		if put(n); putLien(www) != nil || is() != n {
			t.Fatal("page plus récente écrasée")
		}
	}
	if put("<?php echo 'mon site';"); putLien(www) == nil || is() != "<?php echo 'mon site';" {
		t.Fatal("site d'un autre écrasé")
	}
	c := filepath.Join(filepath.Dir(www), "bin", "apache", "apache2.4", "conf", "extra")
	os.MkdirAll(c, 0o755)
	os.WriteFile(filepath.Join(c, "httpd-vhosts.conf"), []byte("<Directory x>\r\n  Require local\r\n</Directory>"), 0o644)
	if apacheOpen(www) {
		t.Fatal("WAMP fermé au réseau, vu ouvert")
	}
	os.WriteFile(filepath.Join(c, "httpd-vhosts.conf"), []byte("# Require local\r\n Require all granted"), 0o644)
	if !apacheOpen(www) {
		t.Fatal("WAMP ouvert, vu fermé")
	}
}

// Le dossier du jeu est déplacé ou supprimé : la partie déjà créée suit, sans doublon.
func TestTwSetup(t *testing.T) {
	a := testApp(t)
	mk := func() string {
		d := filepath.Join(t.TempDir(), "teeworlds-web")
		os.MkdirAll(filepath.Join(d, "page"), 0o755)
		os.MkdirAll(filepath.Join(d, "data", "maps"), 0o755)
		for _, n := range []string{"page/index.html", "teeworlds_partie", "teeworlds_partie.exe"} {
			os.WriteFile(filepath.Join(d, n), []byte("x"), 0o755)
		}
		return d
	}
	if a.twSetup("/nulle/part"); len(a.store.c.Servers) != 0 || a.store.c.TWWeb {
		t.Fatal("créé sans le jeu")
	}
	one, two := mk(), mk()
	a.twSetup(one, two)
	a.twSetup(one)
	if s := a.store.c.Servers; len(s) != 1 || s[0].Install != one || len(a.store.c.Installs[twGame]) != 2 {
		t.Fatal(s, a.store.c.Installs)
	}
	os.RemoveAll(one)
	if a.twSetup(); len(a.store.c.Servers) != 1 || a.store.c.Servers[0].Install != two {
		t.Fatal(a.store.c.Servers[0].Install)
	}
	a.store.edit(func(c *Config) error { c.Servers = nil; return nil })
	if a.twSetup(two); len(a.store.c.Servers) != 0 {
		t.Fatal("serveur supprimé, revenu")
	}
}
