// Serveurs AnnoeuLan : tous les serveurs de jeu de la LAN dans une page web.
package main

import (
	"context"
	"flag"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"sync"
	"syscall"
	"time"

	"serveurs-annoeulan/query"
)

const version = "2.1.0"
const title = "Serveurs AnnoeuLan"

var quitOnce sync.Once

func main() {
	exe, _ := os.Executable()
	dir := flag.String("donnees", filepath.Join(filepath.Dir(exe), "donnees"), "dossier des réglages")
	port := flag.Int("port", 0, "port de la page web")
	quiet := flag.Bool("discret", false, "ne pas ouvrir le navigateur")
	fw := flag.Bool("pare-feu", false, "ajouter les règles du pare-feu (administrateur)")
	noTray := flag.Bool("sans-icone", false, "sans icône près de l'horloge")
	reset := flag.Bool("oublier-code", false, "effacer le code organisateur")
	flag.Parse()
	fatal := func(m string) { messageBox(title, m); os.Exit(1) }
	if err := os.MkdirAll(*dir, 0o755); err != nil {
		fatal("Impossible d'écrire dans " + *dir + ".\nMets le dossier ailleurs, par exemple D:\\Serveurs AnnoeuLan.")
	}
	st, err := openStore(*dir)
	if err != nil {
		fatal("Le fichier de réglages est illisible :\n" + err.Error())
	}
	if *port == 0 {
		*port = st.c.Port
	}
	a := &App{store: st, live: map[string]*Live{}, hosted: map[string]*query.Info{}, quit: make(chan struct{}), port: *port, fails: map[string]*failCount{}}
	a.games, a.order, a.gerrs = loadGames(filepath.Join(filepath.Dir(exe), "jeux"))
	if *fw {
		if err := a.applyFirewall(); err != nil {
			fatal("Pare-feu : " + err.Error())
		}
		return
	}
	home := fmt.Sprintf("http://localhost:%d/", *port)
	l, err := net.Listen("tcp4", fmt.Sprintf(":%d", *port))
	if err != nil {
		if r, e := (&http.Client{Timeout: 2 * time.Second}).Get(home + "api/session"); e == nil {
			b, _ := io.ReadAll(io.LimitReader(r.Body, 200))
			r.Body.Close()
			if len(b) > 0 && b[0] == '{' { // déjà lancé : on montre la page
				if !*quiet { // déjà lancé : on ouvre le panneau LAN
					openBrowser((&App{store: st, port: *port}).panelURL())
				}
				return
			}
		}
		fatal(fmt.Sprintf("Le port %d est déjà utilisé par un autre programme.\nChange « port » dans %s.", *port, filepath.Join(*dir, "config.json")))
	}
	if *reset {
		st.edit(func(c *Config) error { c.Salt, c.Hash, c.Sessions = "", "", map[string]int64{}; return nil })
	}
	a.mon = newMonitor(a)
	a.adopt()
	for _, e := range a.gerrs {
		a.mon.event("warn", "", "Fiche de jeu : "+e)
	}
	a.autoSite()
	go a.mon.loop()
	go a.watch()
	go a.watchHosted()
	go a.autoScan()
	srv := &http.Server{Handler: a.routes(), ReadHeaderTimeout: 10 * time.Second, ReadTimeout: 30 * time.Second, IdleTimeout: 2 * time.Minute, MaxHeaderBytes: 32 << 10}
	go srv.Serve(l)
	fmt.Println(title, version, "→", home)
	go func() { // démarrages automatiques, l'un après l'autre
		var ids []string
		st.read(func(c *Config) {
			for _, s := range c.Servers {
				if s.AutoStart {
					ids = append(ids, s.ID)
				}
			}
		})
		for _, id := range ids {
			a.mu.Lock()
			on := a.lv(id).Run != nil
			a.mu.Unlock()
			if !on {
				a.start(id, false)
				time.Sleep(2 * time.Second)
			}
		}
	}()
	sig := make(chan os.Signal, 1)
	signal.Notify(sig, os.Interrupt, syscall.SIGTERM)
	go func() { <-sig; a.shutdown(true) }()
	if !*quiet {
		go openBrowser(a.panelURL())
	}
	if *noTray {
		<-a.quit
	} else {
		runTray(a)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	srv.Shutdown(ctx)
	time.Sleep(200 * time.Millisecond)
	a.mon.save()
}

// shutdown arrête proprement les serveurs puis le panneau.
func (a *App) shutdown(servers bool) {
	quitOnce.Do(func() {
		if servers {
			a.stopAll()
		}
		close(a.quit)
	})
}
