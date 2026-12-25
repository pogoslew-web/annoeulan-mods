package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"slices"
	"sort"
	"strings"
	"sync"
	"time"

	"serveurs-annoeulan/query"

	"github.com/shirou/gopsutil/v4/process"
)

const (
	stStopped  = "stopped"
	stStarting = "starting"
	stRunning  = "running"
	stSilent   = "silent" // lancé mais ne répond plus
	stStopping = "stopping"
	stCrashed  = "crashed"
)

// Run : ce qu'il faut pour retrouver un serveur après un redémarrage du panneau
type Run struct {
	PID     int            `json:"pid"`
	Created int64          `json:"created"`
	Since   int64          `json:"since"`
	Log     string         `json:"log"`
	LogFrom int64          `json:"logFrom"`
	Exe     string         `json:"exe"`
	IP      string         `json:"ip"`
	Ports   map[string]int `json:"ports"` // ceux du lancement, même si les réglages changent
}

type Live struct {
	op       sync.Mutex // un seul démarrage ou arrêt à la fois
	State    string
	Run      *Run
	Want     bool
	Error    string
	Restarts int
	crashes  []time.Time
	Info     *query.Info
	InfoAt   time.Time
	answered bool
	misses   int
	busy     bool
	stdin    *os.File
	done     chan struct{} // fermé quand le programme s'arrête
	cpuPrev  float64
	cpuAt    time.Time
	CPU      float64
	Mem      uint64
	Hist     *Series
	lastCmd  time.Time
	cmdMu    sync.Mutex
	last     *Run         // dernière partie, pour relire sa console
	Res      *MatchResult // serveur d'un match de tournoi : scores lus
	resLog   string
	resOff   int64
}

type App struct {
	store  *Store
	games  map[string]*Game
	order  []string
	gerrs  []string
	mu     sync.Mutex
	live   map[string]*Live
	hosted map[string]*query.Info
	mon    *Monitor
	quit   chan struct{}
	scan   Scanner
	prep   Prep
	zips   zipCache
	port   int
	fails  map[string]*failCount
}

func (a *App) lv(id string) *Live {
	l := a.live[id]
	if l == nil {
		l = &Live{State: stStopped, Hist: newSeries()}
		a.live[id] = l
	}
	return l
}

func (a *App) runFile() string { return filepath.Join(a.store.dir, "en-cours.json") }

func (a *App) saveRuns() {
	a.mu.Lock()
	m := map[string]*Run{}
	for id, l := range a.live {
		if l.Run != nil {
			m[id] = l.Run
		}
	}
	b, _ := json.Marshal(m)
	a.mu.Unlock()
	writeAtomic(a.runFile(), b)
}

func created(pid int) int64 {
	p, err := process.NewProcess(int32(pid))
	if err != nil {
		return 0
	}
	t, err := p.CreateTime()
	if err != nil {
		return 0
	}
	return t
}

// adopt retrouve les serveurs encore lancés (panneau fermé brutalement ou mis à jour).
func (a *App) adopt() {
	b, err := os.ReadFile(a.runFile())
	if err != nil {
		return
	}
	m := map[string]*Run{}
	json.Unmarshal(b, &m)
	for id, r := range m {
		s := a.store.get(id)
		if s == nil || r == nil || r.PID <= 0 {
			continue
		}
		if c := created(r.PID); c == 0 || abs(c-r.Created) > 1500 {
			a.mon.event("warn", id, "arrêté pendant que le panneau était fermé")
			continue
		}
		a.mu.Lock()
		l := a.lv(id)
		l.Run, l.State, l.Want, l.done = r, stStarting, true, make(chan struct{})
		a.mu.Unlock()
		a.mon.event("info", id, "retrouvé, toujours lancé")
		go func() {
			for created(r.PID) == r.Created {
				time.Sleep(time.Second)
			}
			a.exited(id, l, r, -1)
		}()
	}
}

func abs(x int64) int64 { return max(x, -x) }

// ---- adresses

func (a *App) lanIP() string {
	want := ""
	a.store.read(func(c *Config) { want = c.IP })
	l := localIPs()
	if want != "" && slices.Contains(l, want) {
		return want
	}
	if len(l) > 0 {
		return l[0]
	}
	return "127.0.0.1"
}

func localIPs() []string {
	type ipw struct {
		ip string
		w  int
	}
	var l []ipw
	ifs, _ := net.Interfaces()
	for _, i := range ifs {
		if i.Flags&net.FlagUp == 0 || i.Flags&net.FlagLoopback != 0 {
			continue
		}
		name := strings.ToLower(i.Name)
		virtual := false
		for _, v := range []string{"virtual", "vethernet", "vmware", "docker", "wsl", "hamachi", "tailscale", "zerotier", "loopback", "bluetooth", "vpn", "br-", "veth"} {
			virtual = virtual || strings.Contains(name, v)
		}
		wifi := strings.Contains(name, "wi-fi") || strings.Contains(name, "wifi") || strings.Contains(name, "wlan") || strings.Contains(name, "sans fil") || strings.HasPrefix(name, "wl")
		as, _ := i.Addrs()
		for _, x := range as {
			n, ok := x.(*net.IPNet)
			if !ok || n.IP.To4() == nil {
				continue
			}
			ip := n.IP.To4()
			w := 1 // le câble d'abord, avec l'adresse donnée par le DHCP (ou une adresse fixe du même réseau)
			switch {
			case virtual:
				w = 9
			case ip.IsLinkLocalUnicast() && ip.String() == "169.254.1.10":
				w = 4 // LAN sans DHCP : adresse fixe conseillée autrefois
			case ip.IsLinkLocalUnicast():
				w = 5 // 169.254.x.x : pas d'adresse reçue du DHCP
			case !ip.IsPrivate():
				w = 8
			case wifi:
				w = 3
			}
			l = append(l, ipw{ip.String(), w})
		}
	}
	sort.SliceStable(l, func(i, j int) bool { return l[i].w < l[j].w })
	out := []string{}
	for _, x := range l {
		out = append(out, x.ip)
	}
	return out
}

// portFree essaie le port sur toutes les adresses : sous Windows, une adresse précise peut être prise
// alors que l'ensemble paraît libre. Une autre erreur que « déjà pris » n'empêche pas de lancer le jeu.
func portFree(port int, proto, ip string) bool {
	for _, h := range []string{"0.0.0.0", "127.0.0.1", ip} {
		addr := fmt.Sprintf("%s:%d", h, port)
		if strings.Contains(proto, "udp") {
			c, err := net.ListenPacket("udp4", addr)
			if err == nil {
				c.Close()
			} else if portTaken(err) {
				return false
			}
		}
		if strings.Contains(proto, "tcp") {
			c, err := net.Listen("tcp4", addr)
			if err == nil {
				c.Close()
			} else if portTaken(err) {
				return false
			}
		}
	}
	return true
}

// freeConsole : la console interne ne sert qu'au panneau. Si son port est encore pris (relance rapide, autre
// programme), la partie démarre avec un autre, sans rien demander à l'organisateur.
func (a *App) freeConsole(s *Server, g *Game, ip string) {
	if g.Control == nil {
		return
	}
	for _, p := range g.Ports {
		n := g.ports(s)[p.Key]
		if p.Key != g.Control.Port || !p.Advanced || p.Fixed || p.Offset != "" || portFree(n, p.Proto, ip) {
			continue
		}
		used := map[int]bool{a.port: true}
		a.store.read(func(c *Config) {
			for _, x := range c.Servers {
				if o := a.games[x.Game]; o != nil {
					for _, q := range o.ports(x) {
						used[q] = true
					}
				}
			}
		})
		for q := n + 1; q < min(n+200, 65500); q++ {
			if !used[q] && portFree(q, p.Proto, ip) {
				s.Ports[p.Key] = q // pour cette fois : s est une copie
				return
			}
		}
	}
}

// ---- démarrage et arrêt

func (a *App) name(s *Server) string {
	if n, _ := s.Settings["name"].(string); n != "" {
		return n
	}
	if g := a.games[s.Game]; g != nil {
		return g.Name
	}
	return s.Game
}

func (a *App) start(id string, auto bool) error {
	a.mu.Lock()
	l := a.lv(id)
	a.mu.Unlock()
	if !l.op.TryLock() {
		return errors.New("une action est déjà en cours sur ce serveur")
	}
	defer l.op.Unlock()
	err := a.launch(id, l, auto)
	if err != nil {
		a.mu.Lock()
		if l.Run == nil {
			l.State, l.Error, l.Want = stCrashed, err.Error(), false
		}
		a.mu.Unlock()
		a.mon.event("error", id, "ne démarre pas : "+err.Error())
	}
	return err
}

func (a *App) launch(id string, l *Live, auto bool) error {
	s := a.store.get(id)
	if s == nil {
		return errors.New("serveur inconnu")
	}
	g := a.games[s.Game]
	if g == nil || g.Kind != "dedicated" {
		return errors.New("la fiche de ce jeu n'existe plus")
	}
	if g.Retired {
		return errors.New("Teeworlds se joue maintenant dans le navigateur : lance « Teeworlds web »")
	}
	a.mu.Lock()
	running := l.Run != nil
	a.mu.Unlock()
	if running {
		return errors.New("déjà lancé")
	}
	exe := g.findExe(s.Install)
	if exe == "" {
		return fmt.Errorf("programme introuvable dans %s", s.Install)
	}
	if s = a.lanPorts(s, g); s == nil {
		return errors.New("serveur inconnu")
	}
	for i := range g.Settings {
		st := &g.Settings[i]
		if b, _ := s.Settings[st.Key].(bool); st.Required != "" && !b {
			return errors.New(st.Required)
		}
	}
	// Une seule partie à la fois pour les jeux dont les fichiers de réglages sont communs
	if g.Single {
		var other string
		a.store.read(func(c *Config) {
			a.mu.Lock()
			defer a.mu.Unlock()
			for _, o := range c.Servers {
				if o.ID != id && o.Install == s.Install && a.lv(o.ID).Run != nil {
					other = a.name(o)
				}
			}
		})
		if other != "" {
			return fmt.Errorf("ce jeu ne permet qu'une partie à la fois par dossier (« %s » est lancé)", other)
		}
	}
	ip := a.lanIP()
	a.freeConsole(s, g, ip)
	v := g.vars(s, s.Install, exe, a.store.dir, ip)
	ports := g.ports(s)
	for _, p := range g.Ports {
		n := ports[p.Key]
		ok := false
		for range 10 { // un port met parfois une seconde à se libérer
			if ok = portFree(n, p.Proto, ip); ok {
				break
			}
			time.Sleep(300 * time.Millisecond)
		}
		if !ok {
			return fmt.Errorf("%s : le %s (%d) est déjà utilisé. Change-le dans les réglages, ou ferme l'autre programme", g.Name, strings.ToLower(p.Label), n)
		}
	}
	if err := g.writeFiles(v, s.Install, exe, a.store.dir); err != nil {
		return err
	}
	args := []string{}
	for _, t := range g.Args {
		x, err := render(t, v)
		if err != nil {
			return err
		}
		for _, p := range strings.Split(x, "\n") {
			if p != "" {
				args = append(args, p)
			}
		}
	}
	args = append(args, query.SplitArgs(s.Args)...)
	prog := exe
	if g.Java {
		var err error
		if prog, err = a.java(); err != nil {
			return err
		}
	}
	cwd := s.Install
	if g.Cwd == "exe" {
		cwd = filepath.Dir(exe)
	} else if g.Cwd != "" {
		cwd = filepath.Join(s.Install, filepath.FromSlash(g.Cwd))
	}
	logs := filepath.Join(a.store.dir, "sorties", id)
	os.MkdirAll(logs, 0o755)
	old, _ := filepath.Glob(filepath.Join(globEscape(logs), "*.log"))
	sort.Strings(old)
	for len(old) > 4 {
		os.Remove(old[0])
		old = old[1:]
	}
	r := &Run{Since: time.Now().Unix(), Log: filepath.Join(logs, time.Now().Format("2006-01-02_15-04-05")+".log"), Exe: exe, IP: "127.0.0.1", Ports: ports}
	out := r.Log
	if g.Bind {
		r.IP = ip
	}
	logFrom := int64(0)
	if g.LogFile != "" && !strings.Contains(g.LogFile, ".pid") {
		if f, err := render(g.LogFile, v); err != nil {
			return err
		} else if st, err := os.Stat(filepath.Join(s.Install, filepath.FromSlash(f))); err == nil {
			logFrom = st.Size()
			if logFrom > 50<<20 && os.Truncate(filepath.Join(s.Install, filepath.FromSlash(f)), 0) == nil {
				logFrom = 0 // journal du jeu devenu trop gros
			}
		}
	}
	p, err := spawn(spawnSpec{exe: prog, dir: cwd, args: args, log: out, stdin: g.Stdin, console: g.Console, visible: g.Visible || s.Window})
	if err != nil {
		return fmt.Errorf("Windows ne peut pas lancer %s : %w", filepath.Base(prog), err)
	}
	r.PID, r.Created = p.pid, created(p.pid)
	if g.LogFile != "" {
		v["pid"] = r.PID
		f, _ := render(g.LogFile, v)
		r.Log, r.LogFrom = filepath.Join(s.Install, filepath.FromSlash(f)), logFrom
	}
	a.mu.Lock()
	l.Run, l.State, l.Want, l.Error = r, stStarting, true, ""
	l.Info, l.InfoAt, l.answered, l.misses = nil, time.Time{}, false, 0
	l.cpuPrev, l.cpuAt, l.CPU, l.Mem = 0, time.Time{}, 0, 0
	l.stdin, l.done = p.stdin, make(chan struct{})
	a.mu.Unlock()
	a.saveRuns()
	msg := "démarré"
	if auto {
		msg = "redémarré tout seul"
	}
	a.mon.event("info", id, msg)
	go func() {
		code := p.wait()
		if p.stdin != nil {
			p.stdin.Close()
		}
		a.exited(id, l, r, code)
	}()
	return nil
}

func (a *App) exited(id string, l *Live, r *Run, code int) {
	a.mu.Lock()
	if l.Run != r {
		a.mu.Unlock()
		return
	}
	l.last = r
	l.Run, l.stdin, l.Info, l.CPU, l.Mem = nil, nil, nil, 0, 0
	close(l.done)
	want := l.Want
	if !want {
		l.State = stStopped
		a.mu.Unlock()
		a.saveRuns()
		a.mon.event("info", id, "arrêté")
		return
	}
	l.State = stCrashed
	l.Error = "Le serveur s'est arrêté tout seul"
	if code != 0 && code != -1 {
		l.Error += fmt.Sprintf(" (code %d)", code)
	}
	if time.Now().Unix()-r.Since < 8 {
		l.Error += " juste après le démarrage : regarde la console"
	}
	now := time.Now()
	l.crashes = append(slices.DeleteFunc(l.crashes, func(t time.Time) bool { return now.Sub(t) > 10*time.Minute }), now)
	n := len(l.crashes)
	a.mu.Unlock()
	a.saveRuns()
	a.mon.event("error", id, l.Error)
	s := a.store.get(id)
	if s == nil || !s.AutoRestart {
		return
	}
	if n >= 5 {
		a.mu.Lock()
		l.Want = false
		l.Error = "5 pannes en 10 minutes : le panneau n'insiste plus. Regarde la console, puis relance."
		a.mu.Unlock()
		a.mon.event("error", id, "5 pannes en 10 minutes, relance automatique arrêtée")
		return
	}
	time.AfterFunc([]time.Duration{3, 3, 10, 20, 30}[n]*time.Second, func() {
		a.mu.Lock()
		again := l.Want && l.Run == nil && l.State == stCrashed
		if again {
			l.Restarts++
		}
		a.mu.Unlock()
		if again {
			a.start(id, true)
		}
	})
}

func (a *App) stop(id string, force bool) error {
	a.mu.Lock()
	l := a.lv(id)
	l.Want = false
	r, done := l.Run, l.done
	if r == nil {
		if l.State == stCrashed {
			l.State, l.Error = stStopped, ""
		}
		l.crashes = nil
		a.mu.Unlock()
		return nil
	}
	first := l.State != stStopping
	l.State = stStopping
	a.mu.Unlock()
	if force {
		killTree(r.PID)
		return nil
	}
	if !first {
		return nil
	}
	s := a.store.get(id)
	wait := 10
	if s != nil && a.games[s.Game] != nil {
		g := a.games[s.Game]
		if g.StopWait > 0 {
			wait = g.StopWait
		}
		if g.Cmd.Stop == "" {
			wait = 0
		} else if _, err := a.command(id, g.Cmd.Stop); err != nil {
			wait = min(wait, 2)
		}
	}
	select {
	case <-done:
		return nil
	case <-time.After(time.Duration(wait) * time.Second):
	}
	killTree(r.PID)
	select {
	case <-done:
		return nil
	case <-time.After(5 * time.Second):
		return errors.New("le programme ne veut pas s'arrêter")
	}
}

func (a *App) restart(id string) error {
	if err := a.stop(id, false); err != nil {
		return err
	}
	a.mu.Lock()
	l := a.lv(id)
	done := l.done
	a.mu.Unlock()
	if done != nil {
		select {
		case <-done:
		case <-time.After(70 * time.Second):
			return errors.New("l'arrêt prend trop de temps")
		}
	}
	return a.start(id, false)
}

// stopAll arrête tout, pour quitter le panneau.
func (a *App) stopAll() {
	a.mu.Lock()
	ids := []string{}
	for id, l := range a.live {
		l.Want = false
		if l.Run != nil {
			ids = append(ids, id)
		}
	}
	a.mu.Unlock()
	var wg sync.WaitGroup
	for _, id := range ids {
		wg.Go(func() { a.stop(id, false) })
	}
	wg.Wait()
	a.saveRuns()
}

func (a *App) java() (string, error) {
	j := ""
	a.store.read(func(c *Config) { j = c.Java })
	if j != "" {
		if _, err := os.Stat(j); err == nil {
			return j, nil
		}
	}
	best := ""
	if runtime.GOOS == "windows" {
		var l []string
		for _, base := range []string{os.Getenv("ProgramFiles"), os.Getenv("ProgramFiles(x86)"), filepath.Join(os.Getenv("LOCALAPPDATA"), "Programs")} {
			for _, v := range []string{"Java", "Eclipse Adoptium", "Microsoft", "Zulu", "BellSoft", "Amazon Corretto"} {
				m, _ := filepath.Glob(filepath.Join(base, v, "*", "bin", "java.exe"))
				l = append(l, m...)
			}
		}
		n := -1
		for _, f := range l { // la version la plus récente
			if x := firstNumber(filepath.Base(filepath.Dir(filepath.Dir(f)))); x > n {
				best, n = f, x
			}
		}
	}
	if best == "" {
		best, _ = exec.LookPath("java")
	}
	if best == "" {
		return "", errors.New("Java est introuvable : installe Java (version 21 ou plus récente pour les derniers Minecraft)")
	}
	return best, nil
}

func firstNumber(s string) int {
	n, in := 0, false
	for _, c := range s {
		if c >= '0' && c <= '9' {
			n, in = n*10+int(c-'0'), true
		} else if in {
			break
		}
	}
	if n == 1 && strings.Contains(s, "1.8") {
		return 8
	}
	return n
}

// ---- commandes

func (a *App) command(id, cmd string) (string, error) {
	s := a.store.get(id)
	if s == nil {
		return "", errors.New("serveur inconnu")
	}
	g := a.games[s.Game]
	a.mu.Lock()
	l := a.lv(id)
	r, in := l.Run, l.stdin
	a.mu.Unlock()
	if r == nil {
		return "", errors.New("le serveur est arrêté")
	}
	if g == nil || g.Control == nil {
		return "", errors.New("ce jeu n'accepte pas de commandes")
	}
	cmd = strings.TrimSpace(strings.Map(func(c rune) rune {
		if c < 32 || c == 127 {
			return ' '
		}
		return c
	}, cmd))
	if cmd == "" || len(cmd) > 500 {
		return "", errors.New("commande vide ou trop longue")
	}
	l.cmdMu.Lock()
	defer l.cmdMu.Unlock()
	if w := time.Duration(g.Control.Gap)*time.Millisecond - time.Since(l.lastCmd); w > 0 {
		time.Sleep(w)
	}
	defer func() { l.lastCmd = time.Now() }()
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	addr := fmt.Sprintf("%s:%d", r.IP, r.Ports[g.Control.Port])
	switch g.Control.Type {
	case "rcon":
		return query.RconSource(ctx, addr, s.Secret, cmd)
	case "quake":
		return query.RconQuake(ctx, addr, s.Secret, cmd)
	case "econ":
		return query.Econ(ctx, addr, s.Secret, cmd)
	case "gbx":
		return query.TrackmaniaCommand(ctx, addr, s.Secret, cmd)
	}
	if in == nil {
		return "", errors.New("la console n'est plus reliée (le panneau a redémarré) : redémarre le serveur pour la retrouver")
	}
	_, err := io.WriteString(in, cmd+"\n")
	return "", err
}

func (a *App) fill(id, tmpl, v string) (string, error) {
	if tmpl == "" {
		return "", errors.New("ce jeu ne permet pas cette action depuis le panneau")
	}
	c, err := render(tmpl, map[string]any{"v": v})
	if err != nil {
		return "", err
	}
	return a.command(id, c)
}

type PlayerRow struct {
	query.Player
	Kick bool `json:"kick"`
}

func (a *App) players(id string) ([]PlayerRow, error) {
	s := a.store.get(id)
	if s == nil || a.games[s.Game] == nil {
		return nil, errors.New("serveur inconnu")
	}
	g := a.games[s.Game]
	a.mu.Lock()
	info := a.lv(id).Info
	a.mu.Unlock()
	out := []PlayerRow{}
	if info == nil {
		return out, nil
	}
	for _, p := range info.List {
		out = append(out, PlayerRow{p, p.ID != "" && g.Cmd.Kick != ""})
	}
	if p := g.Cmd.Players; p != nil && info.Players+info.Bots > 0 {
		t, err := a.command(id, p.Cmd)
		if err != nil {
			return out, nil // la liste simple suffit
		}
		used := map[int]bool{}
		ni, nn, nu := p.re.SubexpIndex("id"), p.re.SubexpIndex("name"), p.re.SubexpIndex("uid")
		for _, m := range p.re.FindAllStringSubmatch(t, 256) {
			name := strings.TrimSpace(query.Uncolor(m[nn]))
			at := -1
			for i := range out {
				if !used[i] && strings.EqualFold(strings.TrimSpace(out[i].Name), name) {
					at = i
					break
				}
			}
			if at < 0 {
				out = append(out, PlayerRow{query.Player{Name: name}, false})
				at = len(out) - 1
			}
			used[at] = true
			out[at].ID = m[ni]
			if p.Bot != "" && nu >= 0 && m[nu] == p.Bot {
				out[at].Bot = true
			}
			out[at].Kick = g.Cmd.Kick != "" && !out[at].Bot
		}
	}
	return out, nil
}

// ---- surveillance

func (a *App) watch() {
	for {
		select {
		case <-a.quit:
			return
		case <-time.After(2 * time.Second):
		}
		a.mu.Lock()
		type job struct {
			id string
			l  *Live
			r  *Run
		}
		var jobs []job
		for id, l := range a.live {
			if l.Run != nil && !l.busy && l.State != stStopping {
				l.busy = true
				jobs = append(jobs, job{id, l, l.Run})
			}
		}
		a.mu.Unlock()
		keepAwake(len(jobs) > 0)
		for _, j := range jobs {
			go a.check(j.id, j.l, j.r)
		}
	}
}

func (a *App) check(id string, l *Live, r *Run) {
	defer func() { a.mu.Lock(); l.busy = false; a.mu.Unlock() }()
	s := a.store.get(id)
	if s == nil {
		return
	}
	g := a.games[s.Game]
	if g == nil {
		return
	}
	age := time.Since(time.Unix(r.Since, 0))
	if st, err := os.Stat(r.Log); err == nil && st.Size() > 64<<20 && !g.Console {
		os.Truncate(r.Log, 0) // sortie bavarde : on garde le disque libre
	}
	if g.Query == nil {
		a.mu.Lock()
		if l.Run == r && l.State == stStarting && age > 3*time.Second {
			l.State = stRunning
		}
		a.mu.Unlock()
		return
	}
	if s.Tag != "" {
		a.scanResult(l, r)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2500*time.Millisecond)
	defer cancel()
	info, err := query.Query(ctx, g.Query.Proto, fmt.Sprintf("%s:%d", r.IP, r.Ports[g.Query.Port]), query.Options{Password: s.Secret})
	limit := 90 * time.Second
	if g.StartWait > 0 {
		limit = time.Duration(g.StartWait) * time.Second
	}
	ev, msg := "", ""
	a.mu.Lock()
	if l.Run != r || l.State == stStopping {
		a.mu.Unlock()
		return
	}
	if err == nil {
		if l.State == stSilent {
			ev, msg = "ok", "répond de nouveau"
		} else if !l.answered {
			ev, msg = "ok", "en ligne"
		}
		l.State, l.Info, l.InfoAt, l.answered, l.misses, l.Error = stRunning, info, time.Now(), true, 0, ""
		if s.Tag != "" {
			l.setLive(info)
		}
	} else {
		l.misses++
		if l.answered && l.misses == 5 {
			l.State, l.Info, l.Error = stSilent, nil, "Le serveur ne répond plus"
			ev, msg = "warn", "ne répond plus"
		}
		if !l.answered && l.State == stStarting && age > limit {
			l.State, l.Error = stSilent, "Lancé, mais il ne répond pas au panneau. S'il marche dans le jeu, tout va bien."
			ev, msg = "warn", "lancé mais ne répond pas au panneau"
		}
	}
	a.mu.Unlock()
	if ev != "" {
		a.mon.event(ev, id, msg)
	}
}

func (a *App) watchHosted() {
	for {
		var l []Hosted
		a.store.read(func(c *Config) {
			for _, h := range c.Hosted {
				l = append(l, *h)
			}
		})
		res := map[string]*query.Info{}
		var mu sync.Mutex
		var wg sync.WaitGroup
		for _, h := range l {
			g := a.games[h.Game]
			if g == nil || g.Query == nil || h.Addr == "" || g.Query.Proto == "trackmania" {
				continue
			}
			wg.Go(func() {
				port := h.Port
				for _, p := range g.Ports { // décalage habituel entre le port du jeu et celui d'interrogation
					if p.Key == g.Query.Port && p.Key != "port" {
						if port == g.Ports[0].Default || port == 0 {
							port = p.Default
						} else if p.Offset != "" {
							port += p.Default - g.Ports[0].Default
						}
					}
				}
				if port == 0 {
					port = g.Ports[0].Default
				}
				ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
				defer cancel()
				if i, err := query.Query(ctx, g.Query.Proto, fmt.Sprintf("%s:%d", h.Addr, port), query.Options{}); err == nil {
					mu.Lock()
					res[h.ID] = i
					mu.Unlock()
				}
			})
		}
		wg.Wait()
		a.mu.Lock()
		a.hosted = res
		a.mu.Unlock()
		select {
		case <-a.quit:
			return
		case <-time.After(5 * time.Second):
		}
	}
}

func descendants(pid int) []int { return descendantsIn(processTable(), pid) }

// descendantsIn : le programme et ses enfants. Windows réutilise les numéros des programmes fermés :
// un « enfant » plus vieux que son parent est un autre programme, on n'y touche pas.
func descendantsIn(t map[int]int, pid int) []int {
	out := []int{pid}
	for i := 0; i < len(out) && len(out) < 500; i++ {
		up := out[i]
		for p, parent := range t {
			if parent == up && p != up && !slices.Contains(out, p) && created(p) >= created(up) {
				out = append(out, p)
			}
		}
	}
	return out
}

// lanPorts remet dans la plage du jeu un serveur créé ailleurs, par exemple Teeworlds sur 8313 au lieu de 8304 à 8310, et donne un autre
// port à celui dont le port sert déjà à une partie en cours.
func (a *App) lanPorts(s *Server, g *Game) *Server {
	cur := g.ports(s)
	busy := map[int]bool{} // ports des autres parties en cours
	a.store.read(func(c *Config) {
		a.mu.Lock()
		defer a.mu.Unlock()
		for _, x := range c.Servers {
			if o := a.games[x.Game]; o != nil && x.ID != s.ID && a.lv(x.ID).Run != nil {
				for _, n := range o.ports(x) {
					busy[n] = true
				}
			}
		}
	})
	bad := false
	for _, p := range g.Ports {
		if p.Lan > p.Default && (cur[p.Key] < p.Default || cur[p.Key] > p.Lan || busy[cur[p.Key]]) {
			bad = true
		}
	}
	if !bad {
		return s
	}
	np := a.freePorts(g, s.ID)
	for _, p := range g.Ports {
		if p.Lan > p.Default && (np[p.Key] < p.Default || np[p.Key] > p.Lan) {
			return s // aucun port libre dans la plage : on garde le sien
		}
	}
	if a.store.edit(func(c *Config) error {
		for _, x := range c.Servers {
			if x.ID == s.ID {
				x.Ports = np
			}
		}
		return nil
	}) != nil {
		return s
	}
	for _, p := range g.Ports {
		if p.Lan > p.Default {
			a.mon.event("info", s.ID, fmt.Sprintf("port changé de %d à %d (ports de ce jeu : %d à %d)", cur[p.Key], np[p.Key], p.Default, p.Lan))
		}
	}
	return a.store.get(s.ID)
}
