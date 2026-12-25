package main

import (
	"context"
	"fmt"
	"io/fs"
	"net"
	"net/http"
	"net/netip"
	"os"
	"path"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"time"
)

// Teeworlds web : le jeu dans le navigateur, rien à installer chez les joueurs.
// Le dossier « teeworlds-web », à côté du programme, contient le serveur de jeu et la page (page/). Tant qu'une
// partie tourne, le panneau ouvre sa page sur le port TCP du même numéro que le port du jeu (UDP) : l'adresse
// affichée s'ouvre telle quelle dans un navigateur. Le serveur de jeu, lui, n'écoute que sur ce PC.

const twGame = "teeworldsweb"

// types donnés ici : ceux du registre de Windows sont parfois faux, et le navigateur refuserait la page
var twTypes = map[string]string{
	".html": "text/html; charset=utf-8", ".js": "text/javascript; charset=utf-8", ".css": "text/css; charset=utf-8",
	".wasm": "application/wasm", ".data": "application/octet-stream", ".png": "image/png", ".txt": "text/plain; charset=utf-8",
}

// twSetup : au démarrage, le jeu livré avec le panneau est prêt, avec un serveur à démarrer. Ce serveur n'est
// créé qu'une fois : supprimé par l'organisateur, il ne revient pas.
func (a *App) twSetup(dir string) {
	a.dropRetired()
	g := a.games[twGame]
	if g == nil || g.findExe(dir) == "" {
		return
	}
	create := false
	a.store.edit(func(c *Config) error {
		if c.Installs == nil {
			c.Installs = map[string][]string{}
		}
		addInstall(c, twGame, dir)
		create = !c.TWWeb && !slices.ContainsFunc(c.Servers, func(s *Server) bool { return s.Game == twGame })
		c.TWWeb = true
		return nil
	})
	if !create {
		return
	}
	in := Server{Game: twGame, Install: dir, Public: true, AutoRestart: true, Settings: map[string]any{}, Ports: a.freePorts(g, "")}
	if _, err := a.saveServer(in, "", true); err != nil {
		a.mon.event("warn", "", "Teeworlds web : "+err.Error())
	}
}

// dropRetired retire du panneau les Teeworlds en .exe. Leurs dossiers et leurs zips restent sur le disque, et
// les modèles faits avec le mod (mêmes réglages) servent maintenant à Teeworlds web.
func (a *App) dropRetired() {
	gone := func(id string) bool { g := a.games[id]; return g != nil && g.Retired }
	running := map[string]bool{}
	a.mu.Lock()
	for id, l := range a.live {
		running[id] = l.Run != nil
	}
	a.mu.Unlock()
	var names []string
	find := false
	a.store.read(func(c *Config) {
		for _, s := range c.Servers {
			if gone(s.Game) && !running[s.ID] {
				names = append(names, a.name(s))
			}
		}
		for id := range c.Installs {
			find = find || gone(id)
		}
		find = find || len(names) > 0 || slices.ContainsFunc(c.Templates, func(t *Template) bool { return gone(t.Game) })
	})
	if !find {
		return
	}
	a.store.edit(func(c *Config) error {
		c.Servers = slices.DeleteFunc(c.Servers, func(s *Server) bool { return gone(s.Game) && !running[s.ID] })
		for id := range c.Installs {
			if gone(id) && !slices.ContainsFunc(c.Servers, func(s *Server) bool { return s.Game == id }) {
				delete(c.Installs, id)
			}
		}
		for _, t := range c.Templates {
			if t.Game == "teeworldsae" {
				t.Game = twGame
			}
		}
		c.Templates = slices.DeleteFunc(c.Templates, func(t *Template) bool { return gone(t.Game) })
		return nil
	})
	if len(names) > 0 {
		a.mon.event("info", "", "Teeworlds se joue maintenant dans le navigateur. Retiré du panneau (les dossiers restent) : "+strings.Join(names, ", "))
	}
}

// twPages ouvre et ferme les pages avec les parties, y compris celles retrouvées au démarrage du panneau.
func (a *App) twPages() {
	open := map[int]func(){}
	failed := map[int]bool{}
	for {
		want := a.twRunning()
		for p, end := range open {
			if want[p] == "" {
				end()
				delete(open, p)
			}
		}
		for p := range failed {
			if want[p] == "" {
				delete(failed, p)
			}
		}
		for p, dir := range want {
			if open[p] != nil {
				continue
			}
			end, err := a.twOpen(p, filepath.Join(dir, "page"))
			if err == nil {
				open[p] = end
				delete(failed, p)
			} else if !failed[p] {
				failed[p] = true
				a.mon.event("error", "", fmt.Sprintf("Teeworlds web : la page du port %d ne s'ouvre pas (%v)", p, err))
			}
		}
		select {
		case <-time.After(300 * time.Millisecond):
		case <-a.quit:
			for _, end := range open {
				end()
			}
			return
		}
	}
}

// twRunning : port → dossier du jeu, pour chaque partie lancée.
func (a *App) twRunning() map[int]string {
	var ids []string
	a.store.read(func(c *Config) {
		for _, s := range c.Servers {
			if s.Game == twGame {
				ids = append(ids, s.ID)
			}
		}
	})
	out := map[int]string{}
	a.mu.Lock()
	defer a.mu.Unlock()
	for _, id := range ids {
		if r := a.lv(id).Run; r != nil && r.Ports["port"] > 0 {
			out[r.Ports["port"]] = filepath.Dir(r.Exe)
		}
	}
	return out
}

func (a *App) twOpen(port int, dir string) (func(), error) {
	root, err := os.OpenRoot(dir) // rien n'est lu hors de ce dossier
	if err != nil {
		return nil, err
	}
	l, err := net.Listen("tcp", fmt.Sprintf(":%d", port))
	if err != nil {
		root.Close()
		return nil, err
	}
	ctx, cancel := context.WithCancel(context.Background())
	s := &http.Server{Handler: a.openOnly(twHandler(root.FS(), port)), ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 2 * time.Minute, MaxHeaderBytes: 32 << 10,
		BaseContext: func(net.Listener) context.Context { return ctx }}
	go s.Serve(l)
	return func() {
		s.Close()
		time.AfterFunc(500*time.Millisecond, func() { cancel(); root.Close() }) // les joueurs reçoivent encore « la partie est fermée »
	}, nil
}

// openOnly : la page et les parties en cours s'arrêtent pour une connexion que l'organisateur coupe.
func (a *App) openOnly(h http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if a.refuseClosed(w, r) {
			return
		}
		if r.URL.Path != "/pont" {
			h.ServeHTTP(w, r)
			return
		}
		ctx, cancel := context.WithCancel(r.Context())
		defer cancel()
		go func() {
			for {
				select {
				case <-ctx.Done():
					return
				case <-time.After(time.Second):
					if a.closedTo(r) {
						cancel()
						return
					}
				}
			}
		}()
		h.ServeHTTP(w, r.WithContext(ctx))
	})
}

func twHandler(files fs.FS, port int) http.Handler {
	mux := http.NewServeMux()
	mux.Handle("GET /pont", newBridge(uint16(port), uint16(port)))
	mux.HandleFunc("GET /partie.json", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		fmt.Fprintf(w, `{"port":%d}`, port)
	})
	mux.HandleFunc("GET /", func(w http.ResponseWriter, r *http.Request) {
		n := strings.TrimPrefix(r.URL.Path, "/")
		if n == "" {
			n = "index.html"
		}
		typ := twTypes[strings.ToLower(path.Ext(n))]
		if typ == "" || !fs.ValidPath(n) {
			http.NotFound(w, r)
			return
		}
		if st, err := fs.Stat(files, n); err != nil || !st.Mode().IsRegular() {
			http.NotFound(w, r)
			return
		}
		w.Header().Set("Content-Type", typ)
		r.URL.Path = "/" + n
		if n == "index.html" {
			r.URL.Path = "/" // http.FileServer y ramène /index.html
		}
		http.FileServerFS(files).ServeHTTP(w, r)
	})
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		h := w.Header()
		h.Set("Cache-Control", "no-store") // rien ne reste sur le PC du joueur
		h.Set("X-Content-Type-Options", "nosniff")
		h.Set("Referrer-Policy", "no-referrer")
		h.Set("Content-Security-Policy", "default-src 'self' data: blob:; script-src 'self' 'wasm-unsafe-eval' blob:; "+
			"style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; form-action 'self'; base-uri 'none'")
		if p, _ := playerAddr(r); !onLAN(p) {
			http.Error(w, "Réseau local seulement", http.StatusForbidden)
			return
		}
		if !hostOK(r.Host) {
			http.Error(w, "Adresse inconnue", http.StatusForbidden)
			return
		}
		mux.ServeHTTP(w, r)
	})
}

// onLAN : une adresse de réseau local, ou du même réseau qu'une carte de ce PC.
func onLAN(a netip.Addr) bool {
	if a.IsLoopback() || a.IsPrivate() || a.IsLinkLocalUnicast() {
		return true
	}
	as, _ := net.InterfaceAddrs()
	return a.IsValid() && slices.ContainsFunc(as, func(x net.Addr) bool {
		n, ok := x.(*net.IPNet)
		return ok && n.Contains(a.AsSlice())
	})
}

// twLink : la page http://<PC serveur>/teeworlds est installée et WAMP répond. Regardé toutes les 10 secondes au plus.
func (a *App) twLink() bool {
	d := a.siteDir()
	if d == "" || !exists(filepath.Join(d, "teeworlds", "index.php")) {
		return false
	}
	twSite.Lock()
	defer twSite.Unlock()
	if time.Since(twSite.at) > 10*time.Second {
		c, err := net.DialTimeout("tcp4", "127.0.0.1:80", 200*time.Millisecond)
		if err == nil {
			c.Close()
		}
		twSite.at, twSite.on = time.Now(), err == nil
	}
	return twSite.on
}

var twSite struct {
	sync.Mutex
	at time.Time
	on bool
}
