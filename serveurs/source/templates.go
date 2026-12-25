package main

import (
	"bytes"
	"io"
	"net/http"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"

	"serveurs-annoeulan/query"
)

// servers : une copie de la liste des serveurs.
func (a *App) servers() []*Server {
	var l []*Server
	a.store.read(func(c *Config) {
		for _, s := range c.Servers {
			x := *s
			l = append(l, &x)
		}
	})
	return l
}

// ---- message à toutes les parties

func (a *App) apiBroadcast(r *http.Request) (any, error) {
	var in struct{ Value string }
	if err := body(r, &in); err != nil {
		return nil, err
	}
	v := safeText(in.Value, 150)
	if v == "" {
		return nil, bad("Message vide")
	}
	sent, missed := 0, []string{}
	for _, s := range a.servers() {
		g := a.games[s.Game]
		a.mu.Lock()
		on := a.lv(s.ID).Run != nil
		a.mu.Unlock()
		if g == nil || !on {
			continue
		}
		t := g.Cmd.Broadcast
		if t == "" {
			t = g.Cmd.Say
		}
		m := v
		if g.Ascii {
			m = fold(m)
		}
		if _, err := a.fill(s.ID, t, m); err != nil {
			missed = append(missed, a.name(s))
			continue
		}
		sent++
	}
	return map[string]any{"sent": sent, "missed": missed}, nil
}

// ---- modèles de serveurs

func (a *App) templates() []*Template {
	l := []*Template{}
	a.store.read(func(c *Config) {
		for _, t := range c.Templates {
			x := *t
			l = append(l, &x)
		}
	})
	return l
}

// apiTemplateSave : un modèle fait à partir des réglages d'un serveur.
func (a *App) apiTemplateSave(r *http.Request) (any, error) {
	var in struct{ Name, Server string }
	if err := body(r, &in); err != nil {
		return nil, err
	}
	name := safeText(in.Name, 50)
	s := a.store.get(in.Server)
	if s == nil {
		return nil, httpError{404, "Ce serveur n'existe plus"}
	}
	if name == "" {
		return nil, bad("Donne un nom au modèle")
	}
	t := &Template{ID: randomHex(4), Name: name, Game: s.Game, Settings: map[string]any{}, Public: s.Public, AutoRestart: s.AutoRestart, Window: s.Window}
	for k, v := range s.Settings {
		t.Settings[k] = v
	}
	err := a.store.edit(func(c *Config) error {
		if len(c.Templates) >= 50 {
			return bad("50 modèles au plus")
		}
		for _, x := range c.Templates {
			if strings.EqualFold(x.Name, name) && x.Game == t.Game {
				t.ID = x.ID
				*x = *t // même nom : remplacé
				return nil
			}
		}
		c.Templates = append(c.Templates, t)
		return nil
	})
	return t, err
}

// ---- serveurs des matchs de tournoi (demandés par l'administration du site, sur ce PC)

var reTag = regexp.MustCompile(`^[a-z0-9-]{1,60}$`)

func (a *App) byTag(tag string) *Server {
	for _, s := range a.servers() {
		if s.Tag == tag {
			return s
		}
	}
	return nil
}

func (a *App) template(id string) *Template {
	for _, t := range a.templates() {
		if t.ID == id {
			return t
		}
	}
	return nil
}

// apiMatch crée (ou reprend) le serveur d'un match à partir d'un modèle, le nomme et le lance.
func (a *App) apiMatch(r *http.Request) (any, error) {
	var in struct{ Template, Name, Tag string }
	if err := body(r, &in); err != nil {
		return nil, err
	}
	if !reTag.MatchString(in.Tag) {
		return nil, bad("Match inconnu")
	}
	t := a.template(in.Template)
	if t == nil {
		return nil, httpError{404, "Ce modèle n'existe plus"}
	}
	g := a.games[t.Game]
	if g == nil {
		return nil, bad("La fiche de ce jeu n'existe plus")
	}
	install := ""
	a.store.read(func(c *Config) {
		for _, d := range c.Installs[g.ID] {
			if g.findExe(d) != "" {
				install = d
				break
			}
		}
	})
	if install == "" {
		return nil, bad(g.Name + " n'est pas prêt sur ce PC")
	}
	set := map[string]any{}
	for k, v := range t.Settings {
		set[k] = v
	}
	if n := safeText(in.Name, 60); n != "" {
		set["name"] = n
	}
	srv := Server{Game: g.ID, Install: install, Settings: set, Public: true, AutoRestart: t.AutoRestart, Window: t.Window, Tag: in.Tag}
	id := ""
	if old := a.byTag(in.Tag); old != nil && old.Game == g.ID {
		id, srv.Ports, srv.Install, srv.Args = old.ID, old.Ports, old.Install, old.Args
	} else {
		srv.Ports = a.freePorts(g, "")
	}
	res, err := a.saveServer(srv, id, true)
	if err != nil {
		return nil, err
	}
	id = res.(map[string]any)["id"].(string)
	a.mu.Lock()
	on := a.lv(id).Run != nil
	a.lv(id).crashes = nil
	a.lv(id).Res = nil // nouveau match : pas l'ancien score
	a.mu.Unlock()
	if on {
		go a.restart(id)
	} else if err := a.start(id, false); err != nil {
		return nil, bad(err.Error())
	}
	s := a.store.get(id)
	key := "port"
	if g.Query != nil && g.Query.Port != "" {
		key = g.Query.Port
	}
	addr := a.lanIP()
	if p := g.ports(s)[key]; p > 0 && g.ID == twGame && a.twLink() {
		addr += "/teeworlds/?partie=" + strconv.Itoa(p)
	} else if p > 0 {
		addr += ":" + strconv.Itoa(p)
	}
	return map[string]any{"id": id, "addr": addr, "name": a.name(s), "game": g.Name}, nil
}

// apiMatchEnd arrête puis retire le serveur d'un match joué.
func (a *App) apiMatchEnd(r *http.Request) (any, error) {
	var in struct{ Tag string }
	if err := body(r, &in); err != nil {
		return nil, err
	}
	if !reTag.MatchString(strings.TrimSuffix(in.Tag, "-")) {
		return nil, bad("Match inconnu")
	}
	var l []*Server
	for _, s := range a.servers() {
		if s.Tag != "" && (s.Tag == in.Tag || (strings.HasSuffix(in.Tag, "-") && strings.HasPrefix(s.Tag, in.Tag))) {
			l = append(l, s)
		}
	}
	for _, s := range l {
		go func(id string) {
			a.stop(id, false)
			if err := a.deleteServer(id); err != nil {
				a.mon.event("warn", "", "Serveur du match gardé : "+err.Error())
			}
		}(s.ID)
	}
	return map[string]int{"stopped": len(l)}, nil
}

// ---- scores des matchs : lus sur le serveur, proposés dans l'arbre du tournoi

type ResPlayer struct {
	Name  string `json:"name"`
	Score int    `json:"score"`
	Team  int    `json:"team"` // 0 rouge, 1 bleu (parties par équipes)
}
type ResScores struct {
	Teams   bool        `json:"teams"`
	Red     int         `json:"red"`
	Blue    int         `json:"blue"`
	Players []ResPlayer `json:"players"`
	At      int64       `json:"at"`
}
type MatchResult struct {
	Final   *ResScores `json:"final,omitempty"` // fin de partie annoncée par le jeu (Teeworlds AnnoeuLan)
	Live    *ResScores `json:"live,omitempty"`  // scores du moment (interrogation du serveur)
	pending *ResScores
}

// setLive : les scores du moment ; appelé sous a.mu.
func (l *Live) setLive(info *query.Info) {
	if l.Res == nil {
		l.Res = &MatchResult{}
	}
	sc := &ResScores{At: time.Now().Unix(), Players: []ResPlayer{}}
	for _, p := range info.List {
		if !p.Bot && strings.TrimSpace(p.Name) != "" {
			sc.Players = append(sc.Players, ResPlayer{Name: query.Uncolor(p.Name), Score: p.Score, Team: -1})
		}
	}
	l.Res.Live = sc
}

var reResult = regexp.MustCompile(`ae_result (begin teams=(\d) red=(-?\d+) blue=(-?\d+)|player team=(-?\d+) score=(-?\d+) name=(.*)|end)\s*$`)

// scanResult lit la suite de la sortie du serveur : « ae_result begin / player / end » à chaque fin de partie.
func (a *App) scanResult(l *Live, r *Run) {
	a.mu.Lock()
	if l.resLog != r.Log {
		l.resLog, l.resOff = r.Log, 0
	}
	off := l.resOff
	a.mu.Unlock()
	f, err := os.Open(r.Log)
	if err != nil {
		return
	}
	defer f.Close()
	if st, err := f.Stat(); err != nil || st.Size() < off {
		off = 0 // sortie vidée
	} else if st.Size()-off > 4<<20 {
		off = st.Size() - 4<<20 // très bavard : seulement la fin
	}
	f.Seek(off, io.SeekStart)
	buf, _ := io.ReadAll(io.LimitReader(f, 4<<20))
	end := bytes.LastIndexByte(buf, '\n')
	if end < 0 {
		return
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	l.resOff = off + int64(end) + 1
	if l.Res == nil {
		l.Res = &MatchResult{}
	}
	for _, line := range strings.Split(string(buf[:end]), "\n") {
		m := reResult.FindStringSubmatch(strings.TrimRight(line, "\r"))
		if m == nil {
			continue
		}
		switch {
		case m[2] != "":
			red, _ := strconv.Atoi(m[3])
			blue, _ := strconv.Atoi(m[4])
			l.Res.pending = &ResScores{Teams: m[2] == "1", Red: red, Blue: blue, Players: []ResPlayer{}}
		case m[5] != "" && l.Res.pending != nil && len(l.Res.pending.Players) < 64:
			team, _ := strconv.Atoi(m[5])
			score, _ := strconv.Atoi(m[6])
			l.Res.pending.Players = append(l.Res.pending.Players, ResPlayer{Name: strings.TrimSpace(m[7]), Score: score, Team: team})
		case m[1] == "end" && l.Res.pending != nil:
			l.Res.pending.At = time.Now().Unix()
			l.Res.Final, l.Res.pending = l.Res.pending, nil
		}
	}
}

// apiMatchResults : les scores des serveurs de match dont l'étiquette commence par « prefix ».
func (a *App) apiMatchResults(r *http.Request) (any, error) {
	pre := r.URL.Query().Get("prefix")
	if !reTag.MatchString(strings.TrimSuffix(pre, "-")) {
		return nil, bad("Match inconnu")
	}
	out := map[string]*MatchResult{}
	for _, s := range a.servers() {
		if s.Tag == "" || !strings.HasPrefix(s.Tag, pre) {
			continue
		}
		a.mu.Lock()
		if res := a.lv(s.ID).Res; res != nil {
			c := *res
			c.pending = nil
			out[s.Tag] = &c
		}
		a.mu.Unlock()
	}
	return out, nil
}

// apiPlaying : qui joue où (pour la liste des appareils du Panneau LAN, sur ce PC).
func (a *App) apiPlaying(r *http.Request) (any, error) {
	type row struct {
		Server  string   `json:"server"`
		Game    string   `json:"game"`
		Players []string `json:"players"`
	}
	out := []row{}
	for _, s := range a.servers() {
		g := a.games[s.Game]
		a.mu.Lock()
		info := a.lv(s.ID).Info
		on := a.lv(s.ID).Run != nil
		a.mu.Unlock()
		if g == nil || !on || info == nil {
			continue
		}
		x := row{Server: a.name(s), Game: g.Name, Players: []string{}}
		for _, p := range info.List {
			if n := strings.TrimSpace(query.Uncolor(p.Name)); n != "" && !p.Bot {
				x.Players = append(x.Players, n)
			}
		}
		if len(x.Players) > 0 {
			out = append(out, x)
		}
	}
	return out, nil
}
