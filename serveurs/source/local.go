package main

import (
	"errors"
	"fmt"
	"io/fs"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"slices"
	"sort"
	"strings"
	"sync"
	"time"
)

// ---- recherche des jeux sur les disques

type Found struct {
	Game string `json:"game"`
	Dir  string `json:"dir"`
	Zip  bool   `json:"zip"`
}
type Scanner struct {
	mu      sync.Mutex
	running bool
	stop    bool
	dir     string
	seen    int
	found   []Found
	done    bool
	auto    bool      // recherche lancée toute seule (au démarrage puis régulièrement)
	last    time.Time // fin de la dernière recherche complète
}

// autoScan : les jeux sont cherchés tout seuls sur les disques du PC serveur, au démarrage puis toutes les
// deux heures (jeux ajoutés, disque branché…). Comme les sites, rien à lancer à la main.
func (a *App) autoScan() {
	select {
	case <-time.After(20 * time.Second): // laisse démarrer les serveurs d'abord
	case <-a.quit:
		return
	}
	for {
		if err := a.startScan(drives()); err == nil {
			a.scan.mu.Lock()
			a.scan.auto = true
			a.scan.mu.Unlock()
		}
		select {
		case <-time.After(2 * time.Hour):
		case <-a.quit:
			return
		}
	}
}

var skipDirs = []string{"windows", "$recycle.bin", "system volume information", "winsxs", "node_modules", ".git", "proc", "sys", "dev", "programdata", "$windows.~bt", "windowsapps"}

func (a *App) startScan(roots []string) error {
	s := &a.scan
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.running {
		return bad("La recherche est déjà lancée")
	}
	s.running, s.stop, s.done, s.seen, s.found, s.auto = true, false, false, 0, []Found{}, false
	go func() {
		find := a.exeIndex()
		var zips []string
		for _, root := range roots {
			base := strings.Count(filepath.Clean(root), string(filepath.Separator))
			filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
				if err != nil {
					if d != nil && d.IsDir() {
						return filepath.SkipDir
					}
					return nil
				}
				name := strings.ToLower(d.Name())
				if d.IsDir() {
					if p != root && (slices.Contains(skipDirs, name) || strings.Count(p, string(filepath.Separator))-base > 9) {
						return filepath.SkipDir
					}
					s.mu.Lock()
					s.dir, s.seen = p, s.seen+1
					stop := s.stop
					s.mu.Unlock()
					if stop {
						return filepath.SkipAll
					}
					return nil
				}
				if strings.HasSuffix(name, ".zip") {
					if st, err := d.Info(); err == nil && st.Mode().IsRegular() {
						for _, id := range a.gamesIn(p, st) {
							if !slices.Contains(zips, p) {
								zips = append(zips, p)
							}
							s.mu.Lock()
							s.found = append(s.found, Found{id, p, true})
							s.mu.Unlock()
						}
					}
					return nil
				}
				for _, c := range find(name) {
					dir := filepath.Dir(p)
					for range strings.Count(c.pat, "/") {
						dir = filepath.Dir(dir)
					}
					if c.g.findExe(dir) == "" {
						continue
					}
					s.mu.Lock()
					if f := (Found{c.g.ID, dir, false}); !slices.Contains(s.found, f) {
						s.found = append(s.found, f)
					}
					s.mu.Unlock()
				}
				return nil
			})
		}
		s.mu.Lock()
		found := slices.Clone(s.found)
		s.mu.Unlock()
		a.store.edit(func(c *Config) error {
			for _, f := range found {
				if !f.Zip {
					addInstall(c, f.Game, f.Dir)
				}
			}
			for _, p := range zips {
				if !slices.Contains(c.Zips, p) {
					c.Zips = append(c.Zips, p)
				}
			}
			c.Zips = slices.DeleteFunc(c.Zips, func(p string) bool { return !exists(p) })
			return nil
		})
		s.mu.Lock()
		if !s.stop {
			s.last = time.Now()
		}
		s.running, s.done = false, true
		s.mu.Unlock()
	}()
	return nil
}

func addInstall(c *Config, game, dir string) {
	if !slices.Contains(c.Installs[game], dir) {
		c.Installs[game] = append(c.Installs[game], dir)
	}
}

// ---- pare-feu

// firewallExes : le panneau et tous les programmes de serveur connus.
func (a *App) firewallExes() []string {
	me, _ := os.Executable()
	l := []string{me}
	inst := map[string][]string{}
	a.store.read(func(c *Config) {
		for k, v := range c.Installs {
			inst[k] = slices.Clone(v)
		}
	})
	for id, dirs := range inst {
		g := a.games[id]
		if g == nil || id == twGame { // Teeworlds web : c'est le panneau qui parle au réseau
			continue
		}
		for _, d := range dirs {
			e := g.findExe(d)
			if g.Java && e != "" {
				e, _ = a.java()
			}
			if x := strings.ToLower(filepath.Ext(e)); e != "" && x != ".bat" && !slices.Contains(l, e) {
				l = append(l, e)
			}
		}
	}
	sort.Strings(l[1:])
	return l
}

// applyFirewall est exécuté par la copie du programme lancée en administrateur.
func (a *App) applyFirewall() error {
	var bad []string
	ok := []string{}
	for _, e := range a.firewallExes() {
		name := "AnnoeuLan - " + filepath.Base(e)
		netsh := func(args ...string) error { c := exec.Command("netsh", args...); hideWindow(c); return c.Run() }
		netsh("advfirewall", "firewall", "delete", "rule", "name=all", "dir=in", "program="+e)
		if err := netsh("advfirewall", "firewall", "add", "rule", "name="+name, "dir=in", "action=allow", "program="+e, "profile=any", "remoteip=localsubnet"); err != nil {
			bad = append(bad, filepath.Base(e))
		} else {
			ok = append(ok, e)
		}
	}
	b := strings.Join(ok, "\n")
	if err := os.WriteFile(filepath.Join(a.store.dir, "pare-feu.txt"), []byte(b), 0o644); err != nil {
		return err
	}
	if len(bad) > 0 {
		return errors.New("refusé pour : " + strings.Join(bad, ", "))
	}
	return nil
}

func (a *App) firewallMissing() []string {
	b, _ := os.ReadFile(filepath.Join(a.store.dir, "pare-feu.txt"))
	have := strings.Split(string(b), "\n")
	out := []string{}
	for _, e := range a.firewallExes() {
		if !slices.Contains(have, e) {
			out = append(out, e)
		}
	}
	return out
}

// ---- demandes réservées au PC serveur

func (a *App) localRoutes(api func(string, int, func(*http.Request) (any, error))) {
	api("POST /api/local/templates", local, a.apiTemplateSave)
	api("DELETE /api/local/templates/{id}", local, func(r *http.Request) (any, error) {
		id := r.PathValue("id")
		return nil, a.store.edit(func(c *Config) error {
			c.Templates = slices.DeleteFunc(c.Templates, func(t *Template) bool { return t.ID == id })
			return nil
		})
	})
	api("POST /api/local/match", local, a.apiMatch)
	api("POST /api/local/match/end", local, a.apiMatchEnd)
	api("GET /api/local/match/results", local, a.apiMatchResults)
	api("GET /api/local/playing", local, a.apiPlaying)
	api("POST /api/local/playerhost", local, func(r *http.Request) (any, error) {
		var in struct{ Allow bool }
		if err := body(r, &in); err != nil {
			return nil, err
		}
		return map[string]bool{"playerHost": in.Allow}, a.store.edit(func(c *Config) error { c.PlayerHost = in.Allow; return nil })
	})
	api("GET /api/local/folders", local, func(r *http.Request) (any, error) {
		p := r.URL.Query().Get("path")
		dirs, zips := []string{}, []string{}
		if p == "" {
			return map[string]any{"path": "", "up": "", "dirs": drives(), "zips": zips}, nil
		}
		p = filepath.Clean(p)
		l, err := os.ReadDir(p)
		if err != nil {
			return nil, bad("Dossier illisible")
		}
		for _, e := range l {
			if e.IsDir() && !strings.HasPrefix(e.Name(), "$") {
				dirs = append(dirs, filepath.Join(p, e.Name()))
			} else if strings.EqualFold(filepath.Ext(e.Name()), ".zip") {
				zips = append(zips, filepath.Join(p, e.Name()))
			}
		}
		up := filepath.Dir(p)
		if up == p {
			up = ""
		}
		return map[string]any{"path": p, "up": up, "dirs": dirs, "zips": zips}, nil
	})
	api("POST /api/local/install", local, func(r *http.Request) (any, error) {
		var in struct{ Game, Dir string }
		if err := body(r, &in); err != nil {
			return nil, err
		}
		g := a.games[in.Game]
		if g == nil || g.Kind != "dedicated" {
			return nil, bad("Jeu inconnu")
		}
		if !filepath.IsAbs(in.Dir) {
			return nil, bad("Choisis un dossier")
		}
		d := g.locate(in.Dir)
		if d == "" {
			return nil, bad(fmt.Sprintf("Le serveur de %s n'est pas dans ce dossier. Il faut le fichier %s.", g.Name, strings.Join(g.candidates()[:min(2, len(g.candidates()))], " ou ")))
		}
		return map[string]string{"dir": d}, a.store.edit(func(c *Config) error { addInstall(c, g.ID, d); return nil })
	})
	api("DELETE /api/local/install", local, func(r *http.Request) (any, error) {
		var in struct{ Game, Dir string }
		if err := body(r, &in); err != nil {
			return nil, err
		}
		return nil, a.store.edit(func(c *Config) error {
			for _, s := range c.Servers {
				if s.Game == in.Game && s.Install == in.Dir {
					return bad("Un serveur utilise ce dossier : supprime-le d'abord")
				}
			}
			c.Installs[in.Game] = slices.DeleteFunc(c.Installs[in.Game], func(d string) bool { return d == in.Dir })
			return nil
		})
	})
	api("GET /api/local/scan", local, func(r *http.Request) (any, error) {
		s := &a.scan
		s.mu.Lock()
		defer s.mu.Unlock()
		return map[string]any{"running": s.running, "done": s.done, "dir": s.dir, "seen": s.seen, "found": append([]Found{}, s.found...), "auto": s.auto, "last": unixOr0(s.last)}, nil
	})
	api("POST /api/local/scan", local, func(r *http.Request) (any, error) {
		var in struct {
			Path string
			Stop bool
		}
		if err := body(r, &in); err != nil {
			return nil, err
		}
		if in.Stop {
			a.scan.mu.Lock()
			a.scan.stop = true
			a.scan.mu.Unlock()
			return nil, nil
		}
		if in.Path != "" {
			return nil, a.startScan([]string{filepath.Clean(in.Path)})
		}
		return nil, a.startScan(drives())
	})
	a.shareRoutes(api)
	a.siteRoutes(api)
	api("GET /api/local/settings", local, func(r *http.Request) (any, error) {
		m := map[string]any{"ips": localIPs(), "autostart": autostartGet(), "windows": runtime.GOOS == "windows", "firewall": a.firewallMissing(), "data": a.store.dir, "version": version}
		a.store.read(func(c *Config) {
			m["title"], m["ip"], m["port"], m["java"], m["alerts"] = c.Title, c.IP, c.Port, c.Java, c.Alerts
		})
		j, err := a.java()
		if err != nil {
			j = ""
		}
		m["javaFound"] = j
		return m, nil
	})
	api("POST /api/local/settings", local, func(r *http.Request) (any, error) {
		var in struct {
			Title, IP, Java string
			Port            int
			Autostart       bool
			Alerts          struct{ CPU, RAM, Disk int }
		}
		if err := body(r, &in); err != nil {
			return nil, err
		}
		in.Title = safeText(in.Title, 50)
		if in.Title == "" {
			return nil, bad("Il faut un titre")
		}
		if in.Port < 1024 || in.Port > 65500 {
			return nil, bad("Port du panneau : de 1024 à 65500")
		}
		if in.IP != "" && !slices.Contains(localIPs(), in.IP) {
			return nil, bad("Cette adresse n'est pas celle de ce PC")
		}
		in.Java = strings.Trim(strings.TrimSpace(in.Java), `"`)
		if in.Java != "" {
			if b := strings.ToLower(filepath.Base(in.Java)); b != "java.exe" && b != "java" {
				return nil, bad("Java : choisis le fichier java.exe")
			}
			if _, err := os.Stat(in.Java); err != nil {
				return nil, bad("Java : fichier introuvable")
			}
		}
		for _, x := range []int{in.Alerts.CPU, in.Alerts.RAM} {
			if x < 0 || x > 100 {
				return nil, bad("Alertes : de 0 à 100 %")
			}
		}
		if in.Alerts.Disk < 0 || in.Alerts.Disk > 10000 {
			return nil, bad("Alerte disque incorrecte")
		}
		if in.Autostart != autostartGet() {
			if err := autostartSet(in.Autostart); err != nil {
				return nil, bad(err.Error())
			}
		}
		return map[string]any{"restart": in.Port != a.port}, a.store.edit(func(c *Config) error {
			c.Title, c.IP, c.Java, c.Port = in.Title, in.IP, in.Java, in.Port
			c.Alerts.CPU, c.Alerts.RAM, c.Alerts.Disk = in.Alerts.CPU, in.Alerts.RAM, in.Alerts.Disk
			return nil
		})
	})
	api("POST /api/local/code", local, func(r *http.Request) (any, error) {
		var in struct{ Code string }
		if err := body(r, &in); err != nil {
			return nil, err
		}
		if err := checkCodeFormat(in.Code); err != nil {
			return nil, err
		}
		if err := a.store.setCode(in.Code); err != nil {
			return nil, err
		}
		return a.newCookie()
	})
	// une version plus récente lancée sur ce PC prend la place de celle-ci ; les parties en cours continuent (adopt)
	api("GET /api/local/perf", local, a.perf)
	api("POST /api/local/replace", local, func(r *http.Request) (any, error) {
		go func() { time.Sleep(300 * time.Millisecond); a.shutdown(false) }()
		return nil, nil
	})
	api("POST /api/local/firewall", local, func(r *http.Request) (any, error) {
		if err := elevateFirewall(a.store.dir); err != nil {
			return nil, bad(err.Error())
		}
		return nil, nil
	})
	api("POST /api/local/open", local, func(r *http.Request) (any, error) {
		var in struct{ ID string }
		if err := body(r, &in); err != nil {
			return nil, err
		}
		if s := a.store.get(in.ID); s != nil {
			openFolder(s.Install)
			return nil, nil
		}
		return nil, bad("Serveur inconnu")
	})
	api("POST /api/local/quit", local, func(r *http.Request) (any, error) {
		go func() { time.Sleep(300 * time.Millisecond); a.shutdown(true) }()
		return nil, nil
	})
}
