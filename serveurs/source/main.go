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
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"serveurs-annoeulan/query"
)

const version = "2.14.0"

// edition : « teeworlds » pour Teeworlds Web.exe (fabriquer.sh), le même programme réduit à ce seul jeu. Vide : tous les jeux.
var edition = ""

func solo() bool { return edition == "teeworlds" }

var title = "Serveurs AnnoeuLan"

func init() {
	if solo() {
		title = "Teeworlds Web"
	}
}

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
	tw := filepath.Join(filepath.Dir(exe), "teeworlds-web")
	if solo() && !exists(filepath.Join(tw, "page", "index.html")) {
		fatal("Le dossier « teeworlds-web » n'est pas à côté de ce programme.\nDécompresse tout le zip (clic droit > Extraire tout), puis relance Teeworlds Web.")
	}
	st, err := openStore(*dir)
	if err != nil {
		fatal("Le fichier de réglages est illisible :\n" + err.Error())
	}
	auto := *port == 0
	if auto {
		*port = st.c.Port
	}
	a := &App{store: st, live: map[string]*Live{}, hosted: map[string]*query.Info{}, quit: make(chan struct{}), port: *port, fails: map[string]*failCount{}}
	a.games, a.order, a.gerrs = loadGames(filepath.Join(filepath.Dir(exe), "jeux"))
	if solo() {
		a.games, a.order, a.gerrs = map[string]*Game{twGame: a.games[twGame]}, []string{twGame}, []string{}
	}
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
			if len(b) > 0 && b[0] == '{' && r.Header.Get("X-AnnoeuLan-Edition") == edition { // déjà lancé
				// une version plus ancienne est encore ouverte (par exemple après une mise à jour) : on prend sa place
				if older(r.Header.Get("X-AnnoeuLan-Version"), version) && takeOver(home, r.Header.Get("X-AnnoeuLan-Version") != "", exe) {
					l, err = listenWait(*port)
				} else {
					if !*quiet { // on ouvre le panneau LAN
						openBrowser((&App{store: st, port: *port}).panelURL())
					}
					return
				}
			}
		}
	}
	for i := 0; err != nil && auto && i < 20; i++ { // pris par un autre programme : le premier port libre après lui
		*port++
		if l, err = net.Listen("tcp4", fmt.Sprintf(":%d", *port)); err == nil {
			a.port = *port
		}
	}
	if err != nil {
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
	a.dropRetired()
	if solo() {
		a.twSetup(tw)
	} else {
		a.twSetup(append([]string{tw}, twNear(exe)...)...)
		a.autoSite()
	}
	go a.twLoop()
	go a.twPages()
	go a.mon.loop()
	go a.watch()
	go a.watchHosted()
	if !solo() {
		go a.beacon()
		go a.autoScan()
	}
	go a.watchNets()
	srv := &http.Server{Handler: a.routes(), ReadHeaderTimeout: 10 * time.Second, ReadTimeout: 30 * time.Second, IdleTimeout: 2 * time.Minute, MaxHeaderBytes: 32 << 10}
	go srv.Serve(l)
	fmt.Println(title, version, "→", home)
	go func() { // démarrages automatiques, l'un après l'autre
		var ids []string
		st.read(func(c *Config) {
			for _, s := range c.Servers {
				if g := a.games[s.Game]; s.AutoStart && s.Install != "" && (g == nil || !g.Retired) {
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
		go a.askFirewall(exe)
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

// older dit si la version v (vide : avant 2.1.0, qui ne la donnait pas) est plus ancienne que cur.
func older(v, cur string) bool {
	if v == "" {
		return true
	}
	a, b := strings.Split(v, "."), strings.Split(cur, ".")
	for i := 0; i < 3; i++ {
		x, y := 0, 0
		if i < len(a) {
			x, _ = strconv.Atoi(a[i])
		}
		if i < len(b) {
			y, _ = strconv.Atoi(b[i])
		}
		if x != y {
			return x < y
		}
	}
	return false
}

// takeOver demande à l'ancienne version de se fermer sans arrêter les parties en cours ;
// celles d'avant 2.1.0 ne savent pas le faire : Windows les ferme (les parties continuent).
func takeOver(home string, polite bool, exe string) bool {
	post := func(p string) bool {
		req, _ := http.NewRequest("POST", home+p, strings.NewReader("{}"))
		req.Header.Set("X-AnnoeuLan", "1")
		req.Header.Set("Content-Type", "application/json")
		r, err := (&http.Client{Timeout: 3 * time.Second}).Do(req)
		if err != nil {
			return false
		}
		r.Body.Close()
		return r.StatusCode == 200
	}
	if polite {
		return post("api/local/replace")
	}
	// avant 2.1.0 : « quit » arrêterait aussi les parties, on ne s'en sert que si Windows n'a pas pu la fermer
	return killOld(filepath.Base(exe)) || post("api/local/quit")
}

// listenWait attend que l'ancienne version libère le port (8 s au plus).
func listenWait(port int) (net.Listener, error) {
	var err error
	for i := 0; i < 40; i++ {
		var l net.Listener
		if l, err = net.Listen("tcp4", fmt.Sprintf(":%d", port)); err == nil {
			return l, nil
		}
		time.Sleep(200 * time.Millisecond)
	}
	return nil, err
}
