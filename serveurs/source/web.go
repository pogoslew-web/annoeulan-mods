package main

import (
	"bytes"
	"compress/gzip"
	"embed"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"mime"
	"net"
	"net/http"
	"net/url"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"runtime"
	"slices"
	"sort"
	"strconv"
	"strings"
	"time"

	"serveurs-annoeulan/query"
)

//go:embed web
var webFS embed.FS

type failCount struct {
	n     int
	until time.Time
}

const cookieName = "annoeulan_serveurs"

type httpError struct {
	code int
	msg  string
}

func (e httpError) Error() string { return e.msg }
func bad(m string) error          { return httpError{400, m} }

func remoteIP(r *http.Request) net.IP {
	h, _, _ := net.SplitHostPort(r.RemoteAddr)
	if i := strings.IndexByte(h, '%'); i >= 0 {
		h = h[:i]
	}
	return net.ParseIP(h)
}

// isLocal : la page est ouverte sur le PC serveur lui-même.
func isLocal(r *http.Request) bool {
	ip := remoteIP(r)
	return ip != nil && (ip.IsLoopback() || slices.Contains(localIPs(), ip.String()))
}

// session : organisateur connecté. Sur le PC serveur lui-même, pas de code à taper (comme le panneau LAN,
// qui n'est ouvert que sur ce PC) ; depuis un autre PC de la LAN, le code organisateur reste demandé.
func (a *App) session(r *http.Request) bool {
	if isLocal(r) {
		return true
	}
	c, err := r.Cookie(cookieName)
	return err == nil && a.store.validSession(c.Value)
}
func (a *App) hasCode() bool {
	ok := false
	a.store.read(func(c *Config) { ok = c.Hash != "" })
	return ok
}

// hostOK refuse les noms étrangers (protection contre le « DNS rebinding »).
func hostOK(host string) bool {
	if h, _, err := net.SplitHostPort(host); err == nil {
		host = h
	}
	host = strings.Trim(host, "[]")
	if net.ParseIP(host) != nil || strings.EqualFold(host, "localhost") {
		return true
	}
	me, _ := os.Hostname()
	host = strings.ToLower(host)
	me = strings.ToLower(me)
	return me != "" && (host == me || host == me+".local")
}

// les serveurs se créent et se lancent sur le PC serveur (règle de la LAN)
var errOnlyHere = httpError{403, "Les serveurs se créent et se lancent depuis le PC serveur."}

const (
	pub   = iota // tout le monde
	admin        // organisateur connecté
	local        // organisateur, sur le PC serveur
)

func (a *App) routes() http.Handler {
	mux := http.NewServeMux()
	api := func(pattern string, level int, f func(r *http.Request) (any, error)) {
		mux.HandleFunc(pattern, func(w http.ResponseWriter, r *http.Request) {
			var v any
			err := a.allow(r, level)
			if err == nil {
				r.Body = http.MaxBytesReader(w, r.Body, 256<<10)
				v, err = f(r)
			}
			w.Header().Set("Content-Type", "application/json; charset=utf-8")
			w.Header().Set("Cache-Control", "no-store")
			if err != nil {
				code := 500
				var h httpError
				if errors.As(err, &h) {
					code = h.code
				}
				w.WriteHeader(code)
				json.NewEncoder(w).Encode(map[string]string{"error": err.Error()})
				return
			}
			if c, ok := v.(*http.Cookie); ok {
				http.SetCookie(w, c)
				v = nil
			}
			if v == nil {
				v = map[string]bool{"ok": true}
			}
			json.NewEncoder(w).Encode(v)
		})
	}
	api("GET /api/public", pub, func(r *http.Request) (any, error) { return a.publicState(r), nil })
	api("GET /api/session", pub, func(r *http.Request) (any, error) {
		return map[string]any{"admin": a.session(r), "local": isLocal(r), "ready": a.hasCode(), "site": isLocal(r) && a.siteDir() != "", "solo": solo()}, nil
	})
	api("POST /api/setup", pub, a.apiSetup)
	api("POST /api/login", pub, a.apiLogin)
	api("POST /api/logout", pub, func(r *http.Request) (any, error) {
		if c, err := r.Cookie(cookieName); err == nil {
			a.store.edit(func(x *Config) error { delete(x.Sessions, tokenKey(c.Value)); return nil })
		}
		return &http.Cookie{Name: cookieName, Path: "/", MaxAge: -1, HttpOnly: true}, nil
	})
	api("GET /api/state", admin, func(r *http.Request) (any, error) { return a.adminState(isLocal(r), a.playerIP(r)), nil })
	api("GET /api/games", admin, func(r *http.Request) (any, error) { return a.gameList(), nil })
	api("GET /api/history", admin, a.apiHistory)
	api("GET /api/events", admin, func(r *http.Request) (any, error) {
		a.mon.mu.Lock()
		defer a.mon.mu.Unlock()
		l := append([]Event{}, a.mon.events...)
		slices.Reverse(l)
		return l, nil
	})
	api("POST /api/servers", admin, a.apiSave)
	api("GET /api/servers/{id}", admin, a.apiServer)
	api("POST /api/servers/{id}", admin, a.apiSave)
	api("DELETE /api/servers/{id}", local, a.apiDelete)
	api("GET /api/options", admin, a.apiOptions)
	api("GET /api/servers/{id}/log", admin, a.apiLog)
	api("GET /api/servers/{id}/players", admin, func(r *http.Request) (any, error) { return a.players(r.PathValue("id")) })
	api("POST /api/servers/{id}/{action}", admin, a.apiAction)
	api("POST /api/hosted", admin, a.apiHosted)
	api("POST /api/broadcast", admin, a.apiBroadcast)
	api("GET /api/templates", admin, func(r *http.Request) (any, error) { return a.templates(), nil })
	api("DELETE /api/hosted/{id}", admin, func(r *http.Request) (any, error) {
		id := r.PathValue("id")
		return nil, a.store.edit(func(c *Config) error {
			c.Hosted = slices.DeleteFunc(c.Hosted, func(h *Hosted) bool { return h.ID == id })
			return nil
		})
	})
	api("POST /api/message", admin, func(r *http.Request) (any, error) {
		var in struct{ Message string }
		if err := body(r, &in); err != nil {
			return nil, err
		}
		return nil, a.store.edit(func(c *Config) error { c.Message = safeText(in.Message, 200); return nil })
	})
	a.localRoutes(api)
	mux.HandleFunc("GET /telecharger/{name}", a.serveShare)
	mux.HandleFunc("GET /api/mapimg", a.serveMapImg)
	mux.HandleFunc("GET /", serveWeb)
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		h := w.Header()
		h.Set("X-Content-Type-Options", "nosniff")
		h.Set("Referrer-Policy", "no-referrer")
		h.Set("X-AnnoeuLan-Edition", edition)
		h.Set("X-AnnoeuLan-Version", version) // le panneau LAN et une nouvelle version y reconnaissent une ancienne encore ouverte
		// la page s'affiche dans le panneau LAN (http://localhost/lan-admin/), et nulle part ailleurs
		anc := "'self' http://localhost:* http://127.0.0.1:*"
		for _, ip := range localIPs() {
			anc += " http://" + ip + ":*"
		}
		h.Set("Content-Security-Policy", "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors "+anc+"; base-uri 'none'; form-action 'self'")
		ip := remoteIP(r)
		if ip == nil || !(ip.IsLoopback() || ip.IsPrivate() || ip.IsLinkLocalUnicast() || slices.Contains(localIPs(), ip.String())) {
			http.Error(w, "Réseau local seulement", 403)
			return
		}
		if a.refuseClosed(w, r) {
			return
		}
		if !hostOK(r.Host) {
			http.Error(w, "Adresse non reconnue : utilise l'adresse IP du PC serveur", 421)
			return
		}
		mux.ServeHTTP(w, r)
	})
}

func (a *App) allow(r *http.Request, level int) error {
	if r.Method != "GET" {
		// Une autre page web ne peut pas ajouter cet en-tête ni changer l'origine
		o, _ := url.Parse(r.Header.Get("Origin"))
		if r.Header.Get("X-AnnoeuLan") != "1" || (r.Header.Get("Origin") != "" && (o == nil || o.Host != r.Host)) {
			return httpError{403, "demande refusée"}
		}
	}
	if level >= admin && !a.session(r) {
		return httpError{401, "Connecte-toi avec le code organisateur"}
	}
	if level >= local && !isLocal(r) {
		return httpError{403, "Cette action se fait seulement sur le PC serveur"}
	}
	return nil
}

func body(r *http.Request, v any) error {
	if err := json.NewDecoder(r.Body).Decode(v); err != nil {
		return bad("demande incorrecte")
	}
	return nil
}

func (a *App) newCookie() (any, error) {
	d := 30 * 24 * time.Hour
	t, err := a.store.newSession(d)
	if err != nil {
		return nil, err
	}
	return &http.Cookie{Name: cookieName, Value: t, Path: "/", MaxAge: int(d.Seconds()), HttpOnly: true, SameSite: http.SameSiteStrictMode}, nil
}

func checkCodeFormat(c string) error {
	if n := len([]rune(c)); n < 6 || n > 64 {
		return bad("Le code doit faire de 6 à 64 caractères")
	}
	return nil
}

func (a *App) apiSetup(r *http.Request) (any, error) {
	if a.hasCode() {
		return nil, httpError{403, "Le code existe déjà"}
	}
	if !isLocal(r) {
		return nil, httpError{403, "Le premier réglage se fait sur le PC serveur"}
	}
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
}

func (a *App) apiLogin(r *http.Request) (any, error) {
	ip := remoteIP(r).String()
	a.mu.Lock()
	f := a.fails[ip]
	if f == nil {
		f = &failCount{}
		a.fails[ip] = f
	}
	if left := time.Until(f.until); left > 0 {
		a.mu.Unlock()
		return nil, httpError{429, fmt.Sprintf("Trop d'essais. Attends %d min", int(left.Minutes())+1)}
	}
	f.n++ // compté avant la vérification : des essais simultanés ne passent pas
	if f.n >= 5 {
		f.n, f.until = 0, time.Now().Add(5*time.Minute)
	}
	a.mu.Unlock()
	var in struct{ Code string }
	if err := body(r, &in); err != nil {
		return nil, err
	}
	if len(in.Code) > 300 || !a.store.checkCode(in.Code) {
		return nil, httpError{403, "Code incorrect"}
	}
	a.mu.Lock()
	delete(a.fails, ip)
	a.mu.Unlock()
	return a.newCookie()
}

// ---- états

type serverView struct {
	ID       string      `json:"id"`
	Game     string      `json:"game"`
	GameName string      `json:"gameName"`
	Name     string      `json:"name"`
	State    string      `json:"state"`
	Error    string      `json:"error,omitempty"`
	Map      string      `json:"map,omitempty"`
	Mode     string      `json:"mode,omitempty"`
	Players  int         `json:"players"`
	Bots     int         `json:"bots"`
	Max      int         `json:"max"`
	Password bool        `json:"password"`
	IP       string      `json:"ip"`
	One      bool        `json:"one,omitempty"` // n'est joignable que par cette adresse
	Port     int         `json:"port"`
	Join     string      `json:"join,omitempty"`
	JoinText string      `json:"joinText,omitempty"`
	Web      bool        `json:"web,omitempty"` // lancé, et se joue dans le navigateur, sur son port
	MapName  string      `json:"mapName,omitempty"`
	Play     bool        `json:"play,omitempty"` // la page /teeworlds du site y mène : elle garde le pseudo du joueur
	Host     string      `json:"host,omitempty"`
	Note     string      `json:"note,omitempty"`
	Known    bool        `json:"known"` // le jeu donne le nombre de joueurs
	Since    int64       `json:"since,omitempty"`
	List     []string    `json:"list,omitempty"`
	Admin    *serverMore `json:"admin,omitempty"`
}
type serverMore struct {
	CPU         float64 `json:"cpu"`
	Mem         uint64  `json:"mem"`
	Restarts    int     `json:"restarts"`
	AutoStart   bool    `json:"autoStart"`
	AutoRestart bool    `json:"autoRestart"`
	Public      bool    `json:"public"`
	Install     string  `json:"install"`
	Ping        int     `json:"ping"`
	Line        string  `json:"line,omitempty"` // démarrage : dernière ligne de la console
}

// views : ip est l'adresse de ce PC que le lecteur peut joindre (câble ou Wi-Fi).
func (a *App) views(adminView bool, reach string) []serverView {
	var servers []*Server
	var hosted []Hosted
	a.store.read(func(c *Config) {
		b, _ := json.Marshal(c.Servers)
		json.Unmarshal(b, &servers)
		for _, h := range c.Hosted {
			hosted = append(hosted, *h)
		}
	})
	out, play := []serverView{}, a.twLink()
	a.mu.Lock()
	defer a.mu.Unlock()
	fromInfo := func(v *serverView, i *query.Info) {
		v.Map, v.Mode, v.Players, v.Bots, v.Password = i.Map, i.Mode, i.Players, i.Bots, v.Password || i.Password
		if i.Max > 0 {
			v.Max = i.Max
		}
		for _, p := range i.List {
			if !p.Bot && p.Name != "" && len(v.List) < 64 {
				v.List = append(v.List, p.Name)
			}
		}
	}
	for _, s := range servers {
		l := a.lv(s.ID)
		if g := a.games[s.Game]; g != nil && g.Retired && l.Run == nil {
			continue // encore lancé par l'ancienne version : visible jusqu'à son arrêt
		}
		if !adminView && (!s.Public || (l.State != stRunning && l.State != stStarting && !(l.State == stSilent && !l.answered))) {
			continue
		}
		g := a.games[s.Game]
		ip, one := reach, g != nil && g.oneIP()
		if one { // ce jeu n'écoute que sur une adresse
			if ip = a.lanIP(); l.Run != nil && l.Run.IP != "" {
				ip = l.Run.IP
			}
		}
		v := serverView{ID: s.ID, Game: s.Game, GameName: s.Game, Name: a.name(s), State: l.State, IP: ip, One: one}
		if g != nil {
			v.GameName, v.Port, v.Known = g.Name, g.ports(s)["port"], g.Query != nil
			if l.Run != nil && l.Run.Ports["port"] > 0 {
				v.Port = l.Run.Ports["port"]
			}
			addr := fmt.Sprintf("%s:%d", ip, v.Port)
			rep := strings.NewReplacer("{addr}", addr, "{ip}", ip, "{port}", strconv.Itoa(v.Port))
			v.Join, v.JoinText = rep.Replace(g.Join), rep.Replace(g.JoinText)
			v.Max, _ = toInt(s.Settings["max"])
			v.Map, _ = s.Settings["map"].(string)
			if st := g.setting("mode"); st != nil {
				v.Mode, _ = s.Settings["mode"].(string)
				for _, o := range st.Options {
					if o.V == v.Mode {
						v.Mode = o.Label
					}
				}
			}
		}
		pw, _ := s.Settings["password"].(string)
		v.Password = pw != ""
		mode := v.Mode
		if l.Info != nil {
			fromInfo(&v, l.Info)
		}
		if real := v.Mode; mode != "" {
			v.Mode = mode // le nom français, pas celui du jeu
			for _, o := range g.setting("mode").Options {
				if strings.EqualFold(o.V, real) {
					v.Mode = o.Label // changé dans la partie (vote, organisateur)
				}
			}
		}
		if g != nil && g.Maps != nil {
			v.MapName = g.Maps.Names[v.Map]
		}
		if l.Run != nil {
			v.Since = l.Run.Since
			v.Web = s.Game == twGame && l.State != stStopping
			v.Play = v.Web && play
		}
		if adminView {
			v.Error = l.Error
			v.Admin = &serverMore{CPU: l.CPU, Mem: l.Mem, Restarts: l.Restarts, AutoStart: s.AutoStart, AutoRestart: s.AutoRestart, Public: s.Public, Install: s.Install}
			if l.Info != nil {
				v.Admin.Ping = l.Info.Ping
			}
			if l.State == stStarting {
				v.Admin.Line = l.line
			}
		}
		out = append(out, v)
	}
	for _, h := range hosted {
		v := serverView{ID: h.ID, Game: h.Game, GameName: h.Game, Name: h.Name, State: stRunning, IP: h.Addr, Port: h.Port, Host: h.Host, Note: h.Note, Password: h.Password, Since: h.Since}
		if g := a.games[h.Game]; g != nil {
			v.GameName, v.Max = g.Name, g.Players
		}
		if i := a.hosted[h.ID]; i != nil {
			fromInfo(&v, i)
			v.Known = true
		}
		out = append(out, v)
	}
	return out
}

func (a *App) publicState(r *http.Request) any {
	m := map[string]any{"files": a.playerFiles(), "site": a.defaultSite(), "servers": a.views(false, a.playerIP(r)), "local": isLocal(r), "admin": a.session(r), "ready": a.hasCode(), "now": time.Now().Unix()}
	a.store.read(func(c *Config) { m["title"], m["message"] = c.Title, c.Message })
	if isLocal(r) {
		m["nets"], m["net"], m["netWarning"] = a.nets(), a.netOnly(), a.netWarning()
	}
	return m
}

func (a *App) adminState(loc bool, ip string) any {
	v := a.views(true, ip)
	a.mon.mu.Lock()
	h := a.mon.host
	seq := a.mon.seq
	al := []string{}
	for _, t := range a.mon.active {
		al = append(al, t)
	}
	a.mon.mu.Unlock()
	sort.Strings(al)
	fw := 0
	if loc && runtime.GOOS == "windows" {
		fw = len(a.firewallMissing())
	}
	m := map[string]any{"firewall": fw, "servers": v, "host": h, "seq": seq, "alerts": al, "local": loc, "now": time.Now().Unix(), "ip": ip, "port": a.port, "nets": a.nets(), "net": a.netOnly(), "netWarning": a.netWarning()}
	a.store.read(func(c *Config) { m["title"], m["message"] = c.Title, c.Message })
	return m
}

func (a *App) gameList() any {
	inst := map[string][]string{}
	a.store.read(func(c *Config) {
		for k, v := range c.Installs {
			inst[k] = slices.Clone(v)
		}
	})
	type gv struct {
		*Game
		Installs []string `json:"installs"`
		Zips     []string `json:"zips"`  // zips du jeu trouvés sur ce PC (à préparer)
		Avail    string   `json:"avail"` // ready : prêt ; zip : à préparer ; host : hébergé par un joueur ; absent : pas sur ce PC
		Img      bool     `json:"img"`
	}
	zips := a.zipList()
	l := []gv{}
	for _, id := range a.order {
		g := a.games[id]
		x := gv{Game: g, Installs: []string{}}
		for _, d := range inst[id] {
			if g.findExe(d) != "" {
				x.Installs = append(x.Installs, d)
			}
		}
		x.Zips = append([]string{}, zips[id]...)
		switch {
		case g.Kind == "host":
			x.Avail = "host"
		case len(x.Installs) > 0:
			x.Avail = "ready"
		case len(x.Zips) > 0:
			x.Avail = "zip"
		default:
			x.Avail = "absent"
		}
		f, err := webFS.Open("web/img/" + id + ".jpg")
		if x.Img = err == nil; x.Img {
			f.Close()
		}
		l = append(l, x)
	}
	a.scan.mu.Lock()
	sc := map[string]any{"running": a.scan.running, "last": unixOr0(a.scan.last), "seen": a.scan.seen}
	a.scan.mu.Unlock()
	return map[string]any{"games": l, "errors": a.gerrs, "windows": runtime.GOOS == "windows", "scan": sc}
}

func (a *App) apiHistory(r *http.Request) (any, error) {
	id, day := r.URL.Query().Get("id"), r.URL.Query().Get("range") == "24h"
	pick := func(s *Series) []Point {
		if day {
			return append([]Point{}, s.Slow...)
		}
		return append([]Point{}, s.Fast...)
	}
	if id == "" {
		a.mon.mu.Lock()
		defer a.mon.mu.Unlock()
		return pick(a.mon.hist), nil
	}
	if a.store.get(id) == nil {
		return nil, httpError{404, "serveur inconnu"}
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	return pick(a.lv(id).Hist), nil
}

// ---- serveurs

func (a *App) apiOptions(r *http.Request) (any, error) {
	g := a.games[r.URL.Query().Get("game")]
	if g == nil {
		return nil, httpError{404, "jeu inconnu"}
	}
	in := r.URL.Query().Get("install")
	if !a.registered(g.ID, in) {
		in = ""
	}
	scan := map[string][]Option{}
	for i := range g.Settings {
		if g.Settings[i].Scan != "" {
			scan[g.Settings[i].Key] = g.scanOptions(&g.Settings[i], in)
		}
	}
	return map[string]any{"maps": g.maps(in), "scan": scan, "ports": a.freePorts(g, ""), "flags": g.flagMaps(in)}, nil
}

func (a *App) registered(game, dir string) bool {
	ok := false
	a.store.read(func(c *Config) { ok = slices.Contains(c.Installs[game], dir) })
	return ok
}

// freePorts propose des ports que rien n'utilise, ni maintenant ni dans un autre serveur du panneau.
func (a *App) freePorts(g *Game, except string) map[string]int {
	used, ip := map[int]bool{}, a.lanIP()
	a.store.read(func(c *Config) {
		for _, s := range c.Servers {
			if o := a.games[s.Game]; o != nil && s.ID != except {
				for _, p := range o.ports(s) {
					used[p] = true
				}
			}
		}
	})
	// le jeu ne cherche ses parties en réseau local que sur quelques ports : on les essaie un par un d'abord
	offs := []int{0}
	for _, p := range g.Ports {
		for i := 1; p.Lan > p.Default && i <= p.Lan-p.Default; i++ {
			offs = append(offs, i)
		}
	}
	for off := 10; off < 500; off += 10 {
		offs = append(offs, off)
	}
	for _, off := range offs {
		s := &Server{Ports: map[string]int{}}
		for _, p := range g.Ports {
			s.Ports[p.Key] = p.Default + off
		}
		l, ok := g.ports(s), true
		for _, p := range g.Ports {
			if n := l[p.Key]; !p.Fixed && (n > 65535 || used[n] || !portFree(n, p.Proto, ip)) {
				ok = false
			}
		}
		if ok {
			return l
		}
	}
	return g.ports(&Server{})
}

func (a *App) apiServer(r *http.Request) (any, error) {
	s := a.store.get(r.PathValue("id"))
	if s == nil {
		return nil, httpError{404, "Ce serveur n'existe plus"}
	}
	s.Secret = ""
	if g := a.games[s.Game]; g != nil {
		s.Ports = g.ports(s)
		for i := range g.Settings {
			if _, ok := s.Settings[g.Settings[i].Key]; !ok {
				s.Settings[g.Settings[i].Key] = g.Settings[i].zero()
			}
		}
	}
	return s, nil
}

func (a *App) apiSave(r *http.Request) (any, error) {
	var in Server
	if err := body(r, &in); err != nil {
		return nil, err
	}
	return a.saveServer(in, r.PathValue("id"), isLocal(r))
}

// saveServer crée (id vide) ou modifie un serveur, avec toutes les vérifications.
func (a *App) saveServer(in Server, id string, loc bool) (any, error) {
	old := a.store.get(id)
	if id != "" && old == nil {
		return nil, httpError{404, "Ce serveur n'existe plus"}
	}
	if old == nil && !loc {
		return nil, errOnlyHere
	}
	s := &Server{ID: id, Game: in.Game, Install: in.Install, AutoStart: in.AutoStart, AutoRestart: in.AutoRestart, Public: in.Public, Window: in.Window, Args: strings.TrimSpace(in.Args), Settings: map[string]any{}, Ports: map[string]int{}, Tag: in.Tag}
	if old != nil {
		s.Game, s.Secret, s.Tag = old.Game, old.Secret, old.Tag
	} else {
		s.ID, s.Secret = randomHex(4), randomHex(10)
	}
	g := a.games[s.Game]
	if g == nil || g.Kind != "dedicated" || g.Retired {
		return nil, bad("Ce jeu n'a pas de serveur dédié")
	}
	// Jeu pas encore sur ce PC : le serveur se règle quand même, et se relie au jeu dès qu'il est trouvé (gameDir)
	if s.Install == "" {
		s.Install = a.anyInstall(g)
	} else if old == nil || s.Install != old.Install { // un serveur déjà créé reste réglable si son dossier a disparu
		if !a.registered(g.ID, s.Install) {
			return nil, bad("Dossier du jeu inconnu : ajoute-le d'abord dans le catalogue")
		}
		if g.findExe(s.Install) == "" {
			return nil, bad("Le programme du serveur n'est plus dans ce dossier")
		}
	}
	oldSet := map[string]any{}
	oldArgs := ""
	if old != nil {
		oldSet, oldArgs = old.Settings, old.Args
	}
	if s.Args != oldArgs && !loc {
		return nil, httpError{403, "Les options de lancement se changent seulement sur le PC serveur"}
	}
	if len(s.Args) > 1000 || strings.ContainsAny(s.Args, "\r\n\x00") {
		return nil, bad("Options de lancement incorrectes")
	}
	for i := range g.Settings {
		st := &g.Settings[i]
		v, ok := in.Settings[st.Key]
		if !ok {
			if v, ok = oldSet[st.Key]; !ok {
				v = st.zero()
			}
		}
		n, err := st.normalize(v, g.scanOptions(st, s.Install))
		if err != nil {
			return nil, bad(err.Error())
		}
		if st.Local && !loc {
			prev, has := oldSet[st.Key]
			if !has {
				prev = st.zero()
			}
			if fmt.Sprint(prev) != fmt.Sprint(n) {
				return nil, httpError{403, st.Label + " : seulement sur le PC serveur"}
			}
		}
		s.Settings[st.Key] = n
	}
	seen := map[int]string{}
	for _, p := range g.Ports {
		if n := in.Ports[p.Key]; n != 0 && !p.Fixed {
			if n < 1024 || n > 65500 || n == a.port {
				return nil, bad(p.Label + " : un nombre de 1024 à 65500, différent de celui du panneau")
			}
			s.Ports[p.Key] = n
		}
	}
	for _, p := range g.Ports {
		n := g.ports(s)[p.Key]
		if o := seen[n]; o != "" {
			return nil, bad(fmt.Sprintf("Le port %d est donné deux fois (%s et %s)", n, o, p.Label))
		}
		seen[n] = p.Label
	}
	err := a.store.edit(func(c *Config) error {
		if old == nil {
			if len(c.Servers) >= 100 {
				return bad("100 serveurs au plus")
			}
			c.Servers = append(c.Servers, s)
			return nil
		}
		for i, x := range c.Servers {
			if x.ID == id {
				c.Servers[i] = s
				return nil
			}
		}
		return httpError{404, "Ce serveur n'existe plus"}
	})
	if err != nil {
		return nil, err
	}
	// Ce qui peut changer pendant la partie est appliqué tout de suite ; le reste au prochain démarrage
	a.mu.Lock()
	running := a.lv(s.ID).Run != nil
	a.mu.Unlock()
	need, live := []string{}, false // ce qui attend un redémarrage ; ce qui a changé dans la partie
	if running {
		b1, _ := json.Marshal(old.Ports)
		b2, _ := json.Marshal(s.Ports)
		if !bytes.Equal(b1, b2) {
			need = append(need, "Port")
		}
		if s.Args != old.Args {
			need = append(need, "Options de lancement")
		}
		if s.Install != old.Install {
			need = append(need, "Dossier du jeu")
		}
		if s.Window != old.Window {
			need = append(need, "Fenêtre du serveur")
		}
		reload := false
		vars := map[string]any{}
		for k, v := range s.Settings {
			if t, ok := v.(string); ok && g.Ascii {
				v = fold(t)
			}
			vars[k] = v
		}
		// le mode d'abord : une nouvelle carte se charge alors tout de suite avec lui
		order, mapChanged := []*Setting{}, false
		for _, first := range []bool{true, false} {
			for i := range g.Settings {
				st := &g.Settings[i]
				if st.Reload == first && fmt.Sprint(old.Settings[st.Key]) != fmt.Sprint(s.Settings[st.Key]) {
					order, mapChanged = append(order, st), mapChanged || st.Key == "map"
				}
			}
		}
		for _, st := range order {
			if st.Live == "" {
				need = append(need, st.Label)
				continue
			}
			vars["v"] = vars[st.Key]
			cmd, err := render(st.Live, vars)
			if err == nil {
				_, err = a.command(s.ID, cmd)
			}
			if err != nil {
				need = append(need, st.Label)
				continue
			}
			live, reload = true, reload || st.Reload
		}
		if reload && !mapChanged && len(need) == 0 { // sinon le redémarrage proposé s'en charge
			if _, err := a.command(s.ID, g.Cmd.Reload); err != nil {
				need = append(need, "Mode de jeu")
			}
		}
	}
	return map[string]any{"id": s.ID, "restart": len(need) > 0, "need": need, "live": live}, nil
}

func (a *App) apiDelete(r *http.Request) (any, error) {
	return nil, a.deleteServer(r.PathValue("id"))
}

func (a *App) deleteServer(id string) error {
	a.mu.Lock()
	running := a.lv(id).Run != nil
	a.lv(id).Want = false
	a.mu.Unlock()
	if running {
		return bad("Arrête d'abord ce serveur")
	}
	if s := a.store.get(id); s == nil {
		return httpError{404, "Ce serveur n'existe plus"}
	} else {
		a.mon.event("info", "", "« "+a.name(s)+" » supprimé du panneau")
	}
	err := a.store.edit(func(c *Config) error {
		c.Servers = slices.DeleteFunc(c.Servers, func(s *Server) bool { return s.ID == id })
		return nil
	})
	if err == nil {
		a.mu.Lock()
		delete(a.live, id)
		a.mu.Unlock()
		os.RemoveAll(filepath.Join(a.store.dir, "sorties", id))
	}
	return err
}

func (a *App) apiAction(r *http.Request) (any, error) {
	id := r.PathValue("id")
	s := a.store.get(id)
	if s == nil {
		return nil, httpError{404, "Ce serveur n'existe plus"}
	}
	g := a.games[s.Game]
	if g == nil {
		return nil, bad("La fiche de ce jeu n'existe plus")
	}
	var in struct{ Value string }
	json.NewDecoder(r.Body).Decode(&in)
	say := func(out string, err error) (any, error) {
		if err != nil {
			return nil, bad(err.Error())
		}
		return map[string]string{"output": out}, nil
	}
	switch act := r.PathValue("action"); {
	case (act == "start" || act == "restart") && !isLocal(r):
		return nil, errOnlyHere
	}
	switch r.PathValue("action") {
	case "start":
		a.mu.Lock()
		a.lv(id).crashes = nil
		a.mu.Unlock()
		if err := a.start(id, false); err != nil {
			return nil, bad(err.Error())
		}
	case "stop":
		go a.stop(id, false)
	case "kill":
		return nil, a.stop(id, true)
	case "restart":
		go a.restart(id)
	case "command":
		return say(a.command(id, in.Value))
	case "say":
		v := safeText(in.Value, 150)
		if v == "" {
			return nil, bad("Message vide")
		}
		if g.Ascii {
			v = fold(v)
		}
		return say(a.fill(id, g.Cmd.Say, v))
	case "kick":
		if v := safeText(in.Value, 40); v != "" && v == in.Value {
			return say(a.fill(id, g.Cmd.Kick, v))
		}
		return nil, bad("Ce joueur ne peut pas être exclu depuis le panneau")
	case "slay": // tuer un joueur dans la partie (« kill » arrête le serveur)
		if v := safeText(in.Value, 40); v != "" && v == in.Value && g.Cmd.Slay != "" {
			return say(a.fill(id, g.Cmd.Slay, v))
		}
		return nil, bad("Ce joueur ne peut pas être tué depuis le panneau")
	case "team": // « numéro équipe » : -1 spectateur, 0 rouge (ou joueur), 1 bleu
		var pid, team int
		if n, _ := fmt.Sscanf(in.Value, "%d %d", &pid, &team); n != 2 || pid < 0 || pid > 255 || team < -1 || team > 1 || g.Cmd.Team == "" {
			return nil, bad("Changement d'équipe impossible")
		}
		c, err := render(g.Cmd.Team, map[string]any{"id": pid, "team": team})
		if err != nil {
			return nil, err
		}
		return say(a.command(id, c))
	case "mode": // « mode carte », dans la partie ; les joueurs restent connectés quand le jeu le permet
		st := g.setting("mode")
		mode, mp, _ := strings.Cut(in.Value, " ")
		if st == nil || !slices.ContainsFunc(st.Options, func(o Option) bool { return o.V == mode }) {
			return nil, bad("Mode de jeu inconnu")
		}
		if mp != "" && (!goodMap(mp) || g.setting("map") == nil) {
			return nil, bad("Nom de carte incorrect")
		}
		if err := a.store.edit(func(c *Config) error {
			if x := c.server(id); x != nil {
				x.Settings["mode"] = mode
				if mp != "" {
					x.Settings["map"] = mp
				}
			}
			return nil
		}); err != nil {
			return nil, err
		}
		a.mu.Lock()
		on, now := a.lv(id).Run != nil, ""
		if i := a.lv(id).Info; i != nil {
			now = i.Map
		}
		a.mu.Unlock()
		if !on {
			return nil, nil
		}
		if !st.Reload || g.Cmd.Reload == "" {
			go a.restart(id)
			return map[string]string{"output": "Redémarrage avec le nouveau mode"}, nil
		}
		cmd, err := render(st.Live, map[string]any{"v": mode})
		if err != nil {
			return nil, err
		}
		if _, err := a.command(id, cmd); err != nil {
			return say("", err)
		}
		if mp != "" && mp != now && g.Cmd.Map != "" {
			return say(a.fill(id, g.Cmd.Map, mp))
		}
		return say(a.command(id, g.Cmd.Reload))
	case "map":
		if !goodMap(in.Value) {
			return nil, bad("Nom de carte incorrect")
		}
		if g.setting("map") == nil {
			return nil, bad("Ce jeu n'a pas de choix de carte")
		}
		if err := a.store.edit(func(c *Config) error {
			if x := c.server(id); x != nil {
				x.Settings["map"] = in.Value
			}
			return nil
		}); err != nil {
			return nil, err
		}
		if g.Cmd.Map == "" { // pas de commande : on relance avec la nouvelle carte
			go a.restart(id)
			return map[string]string{"output": "Redémarrage sur la nouvelle carte"}, nil
		}
		return say(a.fill(id, g.Cmd.Map, in.Value))
	default:
		return nil, httpError{404, "action inconnue"}
	}
	return nil, nil
}

// la demande de la liste des joueurs, toutes les 4 secondes, ne remplit pas la console
var reOwnPoll = regexp.MustCompile(`(?mi)^(rcon from 127\.0\.0\.1(:\d+)?: ?"?status"?|.*\]\[econ\]: (cid=\d+|client (accepted|dropped)).*|.*\]\[server\]: (cid=\d+ cmd='status'|id=\d+ addr=.*)|.*STKHost: Received LAN server query)\n`)
var reAnsi = regexp.MustCompile("\x1b\\[[0-9;?]*[A-Za-z]")

// apiLog donne la suite du journal à partir d'une position ; -1 : la fin.
func (a *App) apiLog(r *http.Request) (any, error) {
	id := r.PathValue("id")
	a.mu.Lock()
	run := a.lv(id).Run
	a.mu.Unlock()
	file, from := "", int64(0)
	if run != nil {
		file, from = run.Log, run.LogFrom
	} else {
		a.mu.Lock()
		file, from = a.lastLog(id)
		a.mu.Unlock()
	}
	res := map[string]any{"text": "", "pos": 0, "key": file + strconv.FormatInt(from, 10)}
	f, err := os.Open(file)
	if err != nil {
		return res, nil
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil {
		return res, nil
	}
	size := st.Size()
	if size < from {
		from = 0 // le jeu a recommencé son fichier
	}
	pos, err := strconv.ParseInt(r.URL.Query().Get("pos"), 10, 64)
	const most = 128 << 10
	if err != nil || pos < from || pos > size || r.URL.Query().Get("key") != res["key"] {
		pos = from
		res["reset"] = true
	}
	if size-pos > most {
		pos = size - most
		res["reset"] = true
	}
	b := make([]byte, size-pos)
	n, _ := f.ReadAt(b, pos)
	b = b[:n]
	if i := bytes.LastIndexByte(b, '\n'); i >= 0 && run != nil {
		b = b[:i+1] // jamais de moitié de ligne
	} else if run != nil && len(b) < 4096 {
		b = nil
	}
	res["pos"] = pos + int64(len(b))
	text := reAnsi.ReplaceAllString(latin(b), "")
	if s := a.store.get(id); s != nil && len(s.Secret) > 8 {
		text = strings.ReplaceAll(text, s.Secret, "••••••")
	}
	res["text"] = reOwnPoll.ReplaceAllString(strings.ReplaceAll(text, "\r", ""), "")
	return res, nil
}

func (a *App) lastLog(id string) (string, int64) {
	if l := a.lv(id); l.last != nil {
		return l.last.Log, l.last.LogFrom
	}
	l, _ := filepath.Glob(filepath.Join(globEscape(filepath.Join(a.store.dir, "sorties", id)), "*.log"))
	if len(l) == 0 {
		return "", 0
	}
	sort.Strings(l)
	return l[len(l)-1], 0
}

// latin : les vieux jeux n'écrivent pas en UTF-8.
func latin(b []byte) string {
	var s strings.Builder
	for _, r := range string(bytes.ReplaceAll(b, []byte{0}, nil)) {
		s.WriteRune(r)
	}
	t := s.String()
	if !strings.ContainsRune(t, '\uFFFD') {
		return t
	}
	s.Reset()
	for _, line := range bytes.SplitAfter(b, []byte("\n")) {
		if u := string(line); strings.ToValidUTF8(u, "") == u {
			s.WriteString(u)
			continue
		}
		for _, c := range line {
			s.WriteRune(rune(c))
		}
	}
	return strings.ReplaceAll(s.String(), "\x00", "")
}

func (a *App) apiHosted(r *http.Request) (any, error) {
	var h Hosted
	if err := body(r, &h); err != nil {
		return nil, err
	}
	g := a.games[h.Game]
	if g == nil {
		return nil, bad("Choisis un jeu")
	}
	h.Host, h.Name, h.Note = safeText(h.Host, 40), safeText(h.Name, 60), safeText(h.Note, 150)
	if h.Name == "" {
		h.Name = g.Name
	}
	h.Addr = strings.TrimSpace(h.Addr)
	if h.Addr != "" {
		ip := net.ParseIP(h.Addr)
		if ip == nil || ip.To4() == nil || !(ip.IsPrivate() || ip.IsLinkLocalUnicast() || ip.IsLoopback()) {
			return nil, bad("Adresse : celle du PC sur la LAN, par exemple 192.168.1.20")
		}
	}
	if h.Port < 0 || h.Port > 65535 {
		return nil, bad("Port incorrect")
	}
	if h.Host == "" {
		return nil, bad("Écris qui héberge la partie")
	}
	return nil, a.store.edit(func(c *Config) error {
		for i, x := range c.Hosted {
			if x.ID == h.ID {
				h.Since = x.Since
				c.Hosted[i] = &h
				return nil
			}
		}
		if len(c.Hosted) >= 50 {
			return bad("50 parties annoncées au plus")
		}
		h.ID, h.Since = "h"+randomHex(4), time.Now().Unix()
		c.Hosted = append(c.Hosted, &h)
		return nil
	})
}

func serveWeb(w http.ResponseWriter, r *http.Request) {
	p := strings.TrimPrefix(path.Clean(r.URL.Path), "/")
	if p == "" || p == "." {
		p = "index.html"
	}
	b, err := fs.ReadFile(webFS, "web/"+p)
	if err != nil {
		http.Error(w, "Page introuvable", 404)
		return
	}
	w.Header().Set("Content-Type", mime.TypeByExtension(path.Ext(p)))
	switch path.Ext(p) {
	case ".js":
		w.Header().Set("Content-Type", "text/javascript; charset=utf-8") // le registre Windows se trompe parfois
	case ".css":
		w.Header().Set("Content-Type", "text/css; charset=utf-8")
	case ".html":
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
	case ".svg":
		w.Header().Set("Content-Type", "image/svg+xml")
	case ".jpg", ".ttf", ".png":
		w.Header().Set("Cache-Control", "max-age=86400")
		w.Write(b)
		return
	}
	w.Header().Set("Cache-Control", "no-cache")
	if strings.Contains(r.Header.Get("Accept-Encoding"), "gzip") {
		w.Header().Set("Content-Encoding", "gzip")
		z := gzip.NewWriter(w)
		io.Copy(z, bytes.NewReader(b))
		z.Close()
		return
	}
	w.Write(b)
}

func unixOr0(t time.Time) int64 {
	if t.IsZero() {
		return 0
	}
	return t.Unix()
}
