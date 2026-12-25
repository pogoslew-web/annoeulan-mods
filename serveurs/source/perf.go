package main

import (
	"net/http"
	"slices"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/shirou/gopsutil/v4/process"
)

// Page « Performances » du panneau LAN : mesures du PC en direct, programmes les plus gourmands,
// serveurs de jeux et alertes. Le panneau la lit toutes les 2 s, seulement quand la page est ouverte.

type procUse struct {
	PID  int32   `json:"pid"`
	Name string  `json:"name"`
	CPU  float64 `json:"cpu"` // % de tout le processeur
	Mem  uint64  `json:"mem"`
}

type perfCache struct {
	mu    sync.Mutex
	at    time.Time
	prev  map[int32]float64 // secondes de processeur déjà utilisées, par programme
	names map[int32]string
	top   []procUse
}

var perfC = perfCache{prev: map[int32]float64{}, names: map[int32]string{}}

// topProcs mesure les programmes du PC (au plus une fois par 1,5 s, même si plusieurs pages demandent).
func (m *Monitor) topProcs() []procUse {
	c := &perfC
	c.mu.Lock()
	defer c.mu.Unlock()
	now := time.Now()
	if now.Sub(c.at) < 1500*time.Millisecond {
		return c.top
	}
	dt := now.Sub(c.at).Seconds()
	first := c.at.IsZero()
	c.at = now
	m.mu.Lock()
	cores := float64(max(1, m.host.Cores))
	m.mu.Unlock()
	ps, err := process.Processes()
	if err != nil {
		return c.top
	}
	seen := map[int32]float64{}
	sum := map[string]*procUse{} // un jeu ou un navigateur lance souvent plusieurs programmes du même nom : on les additionne
	for _, p := range ps {
		if p.Pid == 0 || p.Pid == 4 { // inactivité et noyau de Windows
			continue
		}
		t, err := p.Times()
		if err != nil {
			continue
		}
		secs := t.User + t.System
		seen[p.Pid] = secs
		name, ok := c.names[p.Pid]
		if !ok {
			if name, err = p.Name(); err != nil || name == "" {
				continue
			}
			if i := strings.Index(name, " --"); i > 0 { // certains programmes mettent leur ligne de commande dans leur nom
				name = name[:i]
			}
			if r := []rune(name); len(r) > 48 {
				name = string(r[:47]) + "…"
			}
			c.names[p.Pid] = name
		}
		u := sum[strings.ToLower(name)]
		if u == nil {
			u = &procUse{PID: p.Pid, Name: name}
			sum[strings.ToLower(name)] = u
		}
		if before, ok := c.prev[p.Pid]; ok && !first && secs >= before && dt > 0 {
			u.CPU += 100 * (secs - before) / dt / cores
		}
		if mi, err := p.MemoryInfo(); err == nil {
			u.Mem += mi.RSS
		}
	}
	for pid := range c.names {
		if _, ok := seen[pid]; !ok {
			delete(c.names, pid)
		}
	}
	c.prev = seen
	out := make([]procUse, 0, len(sum))
	for _, u := range sum {
		u.CPU = round1(min(100, u.CPU))
		out = append(out, *u)
	}
	sort.Slice(out, func(i, j int) bool {
		if out[i].CPU != out[j].CPU {
			return out[i].CPU > out[j].CPU
		}
		return out[i].Mem > out[j].Mem
	})
	c.top = out[:min(len(out), 12)]
	return c.top
}

func (a *App) perf(r *http.Request) (any, error) {
	m := a.mon
	short := r.URL.Query().Has("court") // moniteur en haut du panneau LAN : sans la liste des programmes ni le journal
	procs := []procUse{}
	if !short {
		procs = m.topProcs()
	}
	m.mu.Lock()
	h := m.host
	h.PerCore = slices.Clone(h.PerCore)
	hist := slices.Clone(m.hist.Fast[max(0, len(m.hist.Fast)-150):]) // 5 dernières minutes
	alerts := []string{}
	for _, t := range m.active {
		alerts = append(alerts, t)
	}
	events := []Event{}
	for i := len(m.events) - 1; i >= 0 && len(events) < 80 && !short; i-- {
		events = append(events, m.events[i])
	}
	m.mu.Unlock()
	sort.Strings(alerts)
	type srv struct {
		Name    string  `json:"name"`
		Game    string  `json:"game"`
		State   string  `json:"state"`
		CPU     float64 `json:"cpu"`
		Mem     uint64  `json:"mem"`
		Players int     `json:"players"`
		Max     int     `json:"max"`
	}
	servers := []srv{}
	for _, v := range a.views(true, a.lanIP()) {
		if v.Admin == nil || v.State == "stopped" {
			continue
		}
		servers = append(servers, srv{v.Name, v.GameName, v.State, v.Admin.CPU, v.Admin.Mem, v.Players, v.Max})
	}
	return map[string]any{"host": h, "hist": hist, "procs": procs, "servers": servers, "alerts": alerts, "events": events, "now": time.Now().Unix(), "version": version}, nil
}
