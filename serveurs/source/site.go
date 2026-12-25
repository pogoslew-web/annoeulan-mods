package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

// Panneau LAN du site (PHP, dans WAMP) : installé par installer-wamp.bat, relié ici tout seul.

const phpGuard = "<?php exit; ?>\n"

var reVersion = regexp.MustCompile(`(?m)^\s*version\s*=\s*([0-9.]+)`)

func versionIn(b []byte) string {
	if m := reVersion.FindSubmatch(b); m != nil {
		return string(m[1])
	}
	return ""
}

// findWWW : le www à côté du programme (installation normale), sinon celui de WAMP sur un disque.
func findWWW() string {
	if me, err := os.Executable(); err == nil {
		if p := filepath.Join(filepath.Dir(filepath.Dir(me)), "www"); exists(filepath.Join(p, "lan-admin", "index.php")) {
			return p
		}
	}
	for _, d := range drives() {
		for _, n := range []string{"wamp64", "wamp", "*/wamp64", "*/wamp"} { // rangé dans un dossier, par exemple D:\Programmes\wamp64
			l, _ := filepath.Glob(filepath.Join(d, filepath.FromSlash(n), "www"))
			for _, p := range l {
				if st, err := os.Stat(p); err == nil && st.IsDir() {
					return p
				}
			}
		}
	}
	return ""
}

// siteDir : dossier www relié, vide si le panneau LAN n'y est pas.
func (a *App) siteDir() string {
	if solo() { // Teeworlds Web ne touche à aucun autre programme
		return ""
	}
	d := ""
	a.store.read(func(c *Config) { d = c.WWW })
	if d != "" {
		if _, err := os.Stat(filepath.Join(d, "lan-admin", "index.php")); err != nil {
			return ""
		}
	}
	return d
}

// panelURL : le panneau LAN (un seul endroit pour tout gérer) s'il répond, sinon la page de ce programme.
func (a *App) panelURL() string {
	if a.siteDir() != "" {
		c := &http.Client{Timeout: 2 * time.Second}
		if r, err := c.Get("http://localhost/lan-admin/"); err == nil {
			r.Body.Close()
			if r.StatusCode == 200 {
				return "http://localhost/lan-admin/#serveurs"
			}
		}
	}
	return fmt.Sprintf("http://localhost:%d/", a.port)
}

// defaultSite : vrai si http://<adresse>/ ouvre un site pour les joueurs.
func (a *App) defaultSite() bool {
	d := a.siteDir()
	if d == "" {
		return false
	}
	b, err := os.ReadFile(filepath.Join(d, "lan-admin", "data", "config.json.php"))
	var c struct {
		Site string `json:"default_site"`
	}
	return err == nil && json.Unmarshal(bytes.TrimPrefix(b, []byte(phpGuard)), &c) == nil && c.Site != ""
}

// linkSite donne au panneau LAN le port de cette page et le dossier des téléchargements.
func (a *App) linkSite() error {
	d := a.siteDir()
	if d == "" {
		return nil
	}
	data := filepath.Join(d, "lan-admin", "data")
	if err := os.MkdirAll(data, 0o755); err != nil {
		return err
	}
	if h := filepath.Join(data, ".htaccess"); !exists(h) {
		if err := os.WriteFile(h, []byte("Require all denied\r\n"), 0o644); err != nil {
			return err
		}
	}
	b, _ := json.Marshal(map[string]any{"port": a.port, "partage": a.shareDir(), "ip": a.lanIP()})
	return replaceFile(filepath.Join(data, "serveurs.json.php"), append([]byte(phpGuard), b...))
}

func exists(p string) bool { _, err := os.Stat(p); return err == nil }

func replaceFile(p string, b []byte) error {
	if old, err := os.ReadFile(p); err == nil && bytes.Equal(old, b) {
		return nil
	}
	if err := os.WriteFile(p+".tmp", b, 0o644); err != nil {
		return err
	}
	return os.Rename(p+".tmp", p)
}

// joinSite relie les deux panneaux.
func (a *App) joinSite(www string) error {
	if !exists(filepath.Join(www, "lan-admin", "index.php")) {
		return bad("Le panneau LAN n'est pas dans " + www + " : lance d'abord installer-wamp.bat du dossier Panneau-LAN")
	}
	if err := a.store.edit(func(c *Config) error { c.WWW = www; return nil }); err != nil {
		return err
	}
	return a.linkSite()
}

// autoSite : au démarrage, rien à régler si l'installateur est passé.
func (a *App) autoSite() {
	if a.siteDir() == "" {
		if w := findWWW(); w == "" || a.joinSite(w) != nil {
			return
		}
	}
	a.linkSite()
}

func (a *App) siteRoutes(api func(string, int, func(*http.Request) (any, error))) {
	api("GET /api/local/site", local, func(r *http.Request) (any, error) {
		www := a.siteDir()
		m := map[string]any{"linked": www != "", "version": ""}
		if www == "" {
			www = findWWW()
		}
		m["www"] = www
		if b, err := os.ReadFile(filepath.Join(www, "lan-admin", "VERSION")); www != "" && err == nil {
			m["version"] = versionIn(b)
		}
		return m, nil
	})
	api("POST /api/local/site", local, func(r *http.Request) (any, error) {
		var in struct{ Dir string }
		if err := body(r, &in); err != nil {
			return nil, err
		}
		d := filepath.Clean(in.Dir)
		if st, err := os.Stat(d); !filepath.IsAbs(d) || err != nil || !st.IsDir() || !strings.EqualFold(filepath.Base(d), "www") {
			return nil, bad("Choisis le dossier « www » de WAMP, par exemple C:\\wamp64\\www")
		}
		return nil, a.joinSite(d)
	})
}
