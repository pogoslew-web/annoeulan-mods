package main

import (
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// Carte abîmée ou qui n'en est pas une : refusée sans planter.
func TestTwMapBad(t *testing.T) {
	d := t.TempDir()
	for name, b := range map[string][]byte{"vide.map": {}, "texte.map": []byte("bonjour"), "faux.map": append([]byte("DATA\x04\x00\x00\x00"), make([]byte, 40)...)} {
		p := filepath.Join(d, name)
		os.WriteFile(p, b, 0o644)
		if _, err := renderTwMap(p, d); err == nil {
			t.Errorf("%s : aurait dû être refusée", name)
		}
	}
}

// Avec les cartes du jeu (dossier TW_TEST : data/maps et data/mapres) : aperçu servi, seulement aux organisateurs.
func TestTwMapImg(t *testing.T) {
	root := os.Getenv("TW_TEST")
	if root == "" {
		t.Skip("TW_TEST non défini")
	}
	a := testApp(t)
	a.store.edit(func(c *Config) error {
		if c.Installs == nil {
			c.Installs = map[string][]string{}
		}
		c.Installs["teeworlds"] = []string{root}
		return nil
	})
	h := a.routes()
	get := func(q, ip string) (int, string) {
		r := httptest.NewRequest("GET", "/api/mapimg?"+q, nil)
		r.RemoteAddr = ip + ":5000"
		r.Host = "localhost:8090"
		w := httptest.NewRecorder()
		h.ServeHTTP(w, r)
		return w.Code, w.Header().Get("Content-Type")
	}
	in := "game=teeworlds&install=" + strings.ReplaceAll(root, "/", "%2F")
	if c, ct := get(in+"&map=dm1", "127.0.0.1"); c != 200 || ct != "image/png" {
		t.Fatalf("dm1 : %d %s", c, ct)
	}
	if c, _ := get(in+"&map=dm1", "127.0.0.1"); c != 200 { // depuis le cache
		t.Fatalf("dm1 (cache) : %d", c)
	}
	if c, _ := get(in+"&map=..%2F..%2Fsecret", "127.0.0.1"); c != 404 {
		t.Fatalf("chemin hors du jeu : %d", c)
	}
	if c, _ := get(in+"&map=dm1", "192.168.1.50"); c != 401 {
		t.Fatalf("sans code depuis un autre PC : %d", c)
	}
	if c, _ := get("game=teeworlds&install=%2Fetc&map=dm1", "127.0.0.1"); c != 404 {
		t.Fatalf("dossier non enregistré : %d", c)
	}
}
