package main

import (
	"context"
	"crypto/rand"
	_ "embed"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Lien des joueurs : http://<PC serveur>/teeworlds, sans numéro de port.
// Avec WAMP, la page est un fichier PHP posé dans www\teeworlds. Sans WAMP, ce programme ouvre lui-même le port 80.
// Dans les deux cas elle cherche les parties sur les ports de Teeworlds, quel que soit le programme qui les a lancées.

//go:embed lien/index.php
var lienPHP string

const twFirst, twLast = 8304, 8310

type twParty struct {
	Port    int    `json:"port"`
	Name    string `json:"name"`
	Mode    string `json:"mode"`
	Map     string `json:"map"`
	Players int    `json:"players"`
	Max     int    `json:"max"`
}

var reLien = regexp.MustCompile(`tw-lien (\d+)`)

func lienVersion(s string) int {
	if m := reLien.FindStringSubmatch(s); m != nil {
		n, _ := strconv.Atoi(m[1])
		return n
	}
	return 0
}

// twInfo : la partie de ce port, pour la page des joueurs et pour le site.
func (a *App) twInfo(port int) twParty {
	p := twParty{Port: port, Name: "Teeworlds"}
	for _, v := range a.views(false, "") {
		if v.Game == twGame && v.Host == "" && v.Port == port {
			p.Name, p.Mode, p.Map, p.Players, p.Max = v.Name, v.Mode, v.Map, v.Players, v.Max
			if v.MapName != "" {
				p.Map = v.MapName
			}
		}
	}
	return p
}

// twParties demande à chaque port de Teeworlds s'il a une partie.
func twParties() []twParty {
	var mu sync.Mutex
	var wg sync.WaitGroup
	found := map[int]twParty{}
	c := &http.Client{Timeout: 400 * time.Millisecond, Transport: &http.Transport{DisableKeepAlives: true}}
	for p := twFirst; p <= twLast; p++ {
		wg.Go(func() {
			r, err := c.Get(fmt.Sprintf("http://127.0.0.1:%d/partie.json", p))
			if err != nil {
				return
			}
			defer r.Body.Close()
			var x twParty
			if r.StatusCode == 200 && json.NewDecoder(io.LimitReader(r.Body, 16<<10)).Decode(&x) == nil && x.Port == p {
				mu.Lock()
				found[p] = x
				mu.Unlock()
			}
		})
	}
	wg.Wait()
	l := []twParty{}
	for p := twFirst; p <= twLast; p++ {
		if x, ok := found[p]; ok {
			l = append(l, x)
		}
	}
	return l
}

// lienHandler : la même page que sous WAMP, servie par ce programme.
func (a *App) lienHandler() http.Handler {
	_, page, _ := strings.Cut(lienPHP, "?>\n")
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		h := w.Header()
		h.Set("Cache-Control", "no-store")
		h.Set("X-Content-Type-Options", "nosniff")
		h.Set("Referrer-Policy", "no-referrer")
		if p, _ := playerAddr(r); !onLAN(p) {
			http.Error(w, "Réseau local seulement", http.StatusForbidden)
			return
		}
		if a.refuseClosed(w, r) {
			return
		}
		if !hostOK(r.Host) {
			http.Error(w, "Adresse inconnue", http.StatusForbidden)
			return
		}
		if r.Method != "GET" && r.Method != "HEAD" {
			http.Error(w, "Demande refusée", http.StatusMethodNotAllowed)
			return
		}
		switch strings.ToLower(r.URL.Path) {
		case "/", "/teeworlds":
			q := ""
			if n, err := strconv.Atoi(r.URL.Query().Get("partie")); err == nil {
				q = "?partie=" + strconv.Itoa(n)
			}
			http.Redirect(w, r, "/teeworlds/"+q, http.StatusFound)
			return
		case "/teeworlds/":
		default:
			http.NotFound(w, r)
			return
		}
		h.Set("X-Teeworlds-Lien", strconv.Itoa(lienVersion(lienPHP)))
		if r.URL.Query().Has("sonde") {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		b := make([]byte, 12)
		rand.Read(b)
		nonce := hex.EncodeToString(b)
		h.Set("Content-Security-Policy", "default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-"+nonce+"'; img-src data:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'")
		h.Set("Content-Type", "text/html; charset=utf-8")
		data, _ := json.Marshal(map[string]any{"host": a.lienHost(r), "parties": twParties()}) // json échappe < > et &
		io.WriteString(w, strings.NewReplacer("<?= $json ?>", string(data), "<?= $nonce ?>", nonce).Replace(page))
	})
}

// lienHost : l'adresse tapée si c'est une IP ou localhost, sinon (nom du PC) celle par laquelle le joueur arrive.
func (a *App) lienHost(r *http.Request) string {
	h := r.Host
	if x, _, err := net.SplitHostPort(h); err == nil {
		h = x
	}
	if ip, err := netip.ParseAddr(h); strings.EqualFold(h, "localhost") || err == nil && ip.Is4() {
		return h
	}
	return a.playerIP(r)
}

// putLien pose la page dans www\teeworlds, ou remplace une version plus ancienne. Un dossier « teeworlds » qui n'est
// pas à nous reste tel quel.
func putLien(www string) error {
	f := filepath.Join(www, "teeworlds", "index.php")
	if b, err := os.ReadFile(f); err == nil {
		if !strings.Contains(string(b), "teeworldsweb") {
			return fmt.Errorf("%s n'est pas à nous", f)
		}
		if lienVersion(string(b)) >= lienVersion(lienPHP) {
			return nil
		}
	} else if exists(filepath.Dir(f)) && !os.IsNotExist(err) {
		return err
	} else if l, _ := os.ReadDir(filepath.Dir(f)); len(l) > 0 {
		return fmt.Errorf("%s n'est pas à nous", filepath.Dir(f))
	}
	if err := os.MkdirAll(filepath.Dir(f), 0o755); err != nil {
		return err
	}
	return replaceFile(f, []byte(lienPHP))
}

var reLocalOnly = regexp.MustCompile(`(?mi)^[ \t]*Require[ \t]+local\b`)

// apacheOpen : WAMP accepte les autres PC. Juste installé, il ne répond qu'à lui-même.
func apacheOpen(www string) bool {
	l, _ := filepath.Glob(filepath.Join(globEscape(filepath.Dir(www)), "bin", "apache", "*", "conf", "extra", "httpd-vhosts.conf"))
	for _, f := range l {
		if b, err := os.ReadFile(f); err != nil || reLocalOnly.Match(b) {
			return false
		}
	}
	return true
}

// lienAnswers : la page des joueurs répond sur le port 80 de ce PC, servie par WAMP ou par l'un de nos programmes.
func lienAnswers() bool {
	c := &http.Client{Timeout: 2 * time.Second, Transport: &http.Transport{DisableKeepAlives: true}, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	r, err := c.Get("http://127.0.0.1/teeworlds/?sonde=1")
	if err != nil {
		return false
	}
	r.Body.Close()
	return r.StatusCode == http.StatusNoContent && r.Header.Get("X-Teeworlds-Lien") != ""
}

// twLink : l'adresse courte IP/teeworlds marche pour les joueurs. Sinon on donne IP:port, qui marche toujours.
func (a *App) twLink() bool { return a.lienOn.Load() }

// twLoop garde le lien en état : WAMP installé, lancé ou fermé après ce programme.
func (a *App) twLoop() {
	var own *http.Server
	end := func() {
		if own != nil {
			own.Close()
			own = nil
		}
	}
	defer end()
	www, look := "", time.Time{}
	for {
		if len(a.installs(twGame)) > 0 {
			if d := a.siteDir(); d != "" {
				www = d
			} else if (www == "" || !exists(www)) && time.Since(look) > time.Minute { // sans réveiller les disques à chaque tour
				www, look = findWWW(), time.Now()
			}
			if www != "" { // le port 80 est à WAMP, même s'il est fermé pour l'instant
				end()
				a.lienOn.Store(putLien(www) == nil && apacheOpen(www) && lienAnswers())
			} else {
				if own == nil {
					if l, err := net.Listen("tcp4", ":80"); err == nil {
						own = &http.Server{Handler: a.lienHandler(), ReadHeaderTimeout: 10 * time.Second, ReadTimeout: 20 * time.Second, IdleTimeout: time.Minute, MaxHeaderBytes: 32 << 10, BaseContext: func(net.Listener) context.Context { return context.Background() }}
						go own.Serve(l)
					}
				}
				a.lienOn.Store(own != nil || lienAnswers())
			}
		}
		select {
		case <-time.After(5 * time.Second):
		case <-a.quit:
			return
		}
	}
}

// askFirewall : au premier lancement, Windows demande une fois l'autorisation. Sans elle, les autres PC verraient le
// site mais pas le jeu.
func (a *App) askFirewall(exe string) {
	if runtime.GOOS != "windows" {
		return
	}
	asked := ""
	a.store.read(func(c *Config) { asked = c.FwAsked })
	for _, e := range a.firewallMissing() {
		if e == exe && asked != exe {
			a.store.edit(func(c *Config) error { c.FwAsked = exe; return nil })
			if err := elevateFirewall(a.store.dir); err != nil {
				a.mon.event("warn", "", "pare-feu : "+err.Error()+". À refaire dans Réglages, sinon les autres PC ne verront pas les parties")
			}
			return
		}
	}
}
