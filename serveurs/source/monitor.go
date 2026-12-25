package main

import (
	"encoding/json"
	"fmt"
	"math"
	"os"
	"path/filepath"
	"runtime"
	"sync"
	"time"

	"github.com/shirou/gopsutil/v4/cpu"
	"github.com/shirou/gopsutil/v4/disk"
	"github.com/shirou/gopsutil/v4/host"
	"github.com/shirou/gopsutil/v4/mem"
	psnet "github.com/shirou/gopsutil/v4/net"
	"github.com/shirou/gopsutil/v4/process"
)

// Series garde 10 minutes au détail (2 s) et 24 heures à la minute.
type Point struct {
	T int64              `json:"t"`
	V map[string]float64 `json:"v"`
}
type Series struct {
	Fast []Point `json:"-"`
	Slow []Point `json:"slow"`
	sum  map[string]float64
	n    float64
	from int64
}

func newSeries() *Series { return &Series{sum: map[string]float64{}} }

func round1(x float64) float64 { return math.Round(x*10) / 10 }

func (s *Series) add(t int64, v map[string]float64) {
	s.Fast = append(s.Fast, Point{t, v})
	if len(s.Fast) > 330 {
		s.Fast = append([]Point{}, s.Fast[len(s.Fast)-300:]...)
	}
	if s.sum == nil {
		s.sum = map[string]float64{}
	}
	if m := t / 60; m != s.from {
		if s.n > 0 {
			avg := map[string]float64{}
			for k, x := range s.sum {
				avg[k] = round1(x / s.n)
			}
			s.Slow = append(s.Slow, Point{s.from * 60, avg})
			for len(s.Slow) > 0 && s.Slow[0].T < t-86400 {
				s.Slow = s.Slow[1:]
			}
		}
		s.sum, s.n, s.from = map[string]float64{}, 0, m
	}
	for k, x := range v {
		s.sum[k] += x
	}
	s.n++
}

type Event struct {
	T      int64  `json:"t"`
	Level  string `json:"level"` // info, ok, warn, error
	Server string `json:"server,omitempty"`
	Name   string `json:"name,omitempty"`
	Text   string `json:"text"`
	N      int64  `json:"n"`
}
type DiskInfo struct {
	Path  string `json:"path"`
	Free  uint64 `json:"free"`
	Total uint64 `json:"total"`
}
type HostInfo struct {
	Name     string     `json:"name"`
	OS       string     `json:"os"`
	CPUName  string     `json:"cpuName"`
	Cores    int        `json:"cores"`
	Uptime   uint64     `json:"uptime"`
	CPU      float64    `json:"cpu"`
	PerCore  []float64  `json:"perCore"`
	MemUsed  uint64     `json:"memUsed"`
	MemTotal uint64     `json:"memTotal"`
	Disks    []DiskInfo `json:"disks"`
	Down     float64    `json:"down"` // octets par seconde
	Up       float64    `json:"up"`
	Read     float64    `json:"read"`
	Write    float64    `json:"write"`
}

type Monitor struct {
	app    *App
	mu     sync.Mutex
	host   HostInfo
	hist   *Series
	events []Event
	seq    int64
	high   map[string]int
	active map[string]string // alertes en cours
	dirty  bool
}

func newMonitor(a *App) *Monitor {
	m := &Monitor{app: a, hist: newSeries(), high: map[string]int{}, active: map[string]string{}}
	if b, err := os.ReadFile(filepath.Join(a.store.dir, "journal.json")); err == nil {
		json.Unmarshal(b, &m.events)
		for _, e := range m.events {
			m.seq = max(m.seq, e.N)
		}
	}
	if b, err := os.ReadFile(filepath.Join(a.store.dir, "historique.json")); err == nil {
		h := map[string]*Series{}
		if json.Unmarshal(b, &h) == nil {
			for id, s := range h {
				if s == nil {
					continue
				}
				s.sum = map[string]float64{}
				if id == "pc" {
					m.hist = s
				} else if a.store.get(id) != nil {
					a.lv(id).Hist = s
				}
			}
		}
	}
	m.host.Cores = runtime.NumCPU()
	if i, err := host.Info(); err == nil {
		m.host.Name, m.host.OS = i.Hostname, i.Platform+" "+i.PlatformVersion
	}
	if c, err := cpu.Info(); err == nil && len(c) > 0 {
		m.host.CPUName = c[0].ModelName
	}
	return m
}

func (m *Monitor) event(level, server, text string) {
	name := ""
	if server != "" {
		if s := m.app.store.get(server); s != nil {
			name = m.app.name(s)
		}
	}
	m.mu.Lock()
	m.seq++
	m.events = append(m.events, Event{time.Now().Unix(), level, server, name, text, m.seq})
	if len(m.events) > 550 {
		m.events = append([]Event{}, m.events[len(m.events)-500:]...)
	}
	m.dirty = true
	m.mu.Unlock()
}

func (m *Monitor) save() {
	m.mu.Lock()
	ev, _ := json.Marshal(m.events)
	dirty := m.dirty
	m.dirty = false
	h := map[string]*Series{"pc": {Slow: m.hist.Slow}}
	m.mu.Unlock()
	m.app.mu.Lock()
	for id, l := range m.app.live {
		if len(l.Hist.Slow) > 0 {
			h[id] = &Series{Slow: l.Hist.Slow}
		}
	}
	b, _ := json.Marshal(h)
	m.app.mu.Unlock()
	if dirty {
		writeAtomic(filepath.Join(m.app.store.dir, "journal.json"), ev)
	}
	writeAtomic(filepath.Join(m.app.store.dir, "historique.json"), b)
}

func (m *Monitor) loop() {
	var netPrev psnet.IOCountersStat
	var diskR, diskW uint64
	var prev time.Time
	saved := time.Now()
	for i := 0; ; i++ {
		start := time.Now()
		h := HostInfo{}
		if per, err := cpu.Percent(0, true); err == nil && len(per) > 0 {
			for _, x := range per {
				h.PerCore = append(h.PerCore, round1(x))
				h.CPU += x / float64(len(per))
			}
			h.CPU = round1(h.CPU)
		} else if all, err := cpu.Percent(0, false); err == nil && len(all) > 0 { // mesure par cœur refusée : au moins le total
			h.CPU = round1(all[0])
		}
		if v, err := mem.VirtualMemory(); err == nil {
			h.MemUsed, h.MemTotal = v.Total-v.Available, v.Total
		}
		h.Uptime, _ = host.Uptime()
		dt := start.Sub(prev).Seconds()
		if n, err := psnet.IOCounters(false); err == nil && len(n) > 0 {
			if !prev.IsZero() && n[0].BytesRecv >= netPrev.BytesRecv && n[0].BytesSent >= netPrev.BytesSent {
				h.Down, h.Up = float64(n[0].BytesRecv-netPrev.BytesRecv)/dt, float64(n[0].BytesSent-netPrev.BytesSent)/dt
			}
			netPrev = n[0]
		}
		if d, err := disk.IOCounters(); err == nil {
			var r, w uint64
			for _, x := range d {
				r += x.ReadBytes
				w += x.WriteBytes
			}
			if !prev.IsZero() && r >= diskR && w >= diskW {
				h.Read, h.Write = float64(r-diskR)/dt, float64(w-diskW)/dt
			}
			diskR, diskW = r, w
		}
		m.mu.Lock()
		h.Disks = m.host.Disks
		m.mu.Unlock()
		if i%15 == 0 {
			h.Disks = []DiskInfo{}
			for _, p := range drives() {
				if u, err := disk.Usage(p); err == nil && u.Total > 0 {
					h.Disks = append(h.Disks, DiskInfo{p, u.Free, u.Total})
				}
			}
		}
		prev = start
		players := m.servers(start)
		m.mu.Lock()
		h.Name, h.OS, h.CPUName, h.Cores = m.host.Name, m.host.OS, m.host.CPUName, m.host.Cores
		m.host = h
		if i > 0 { // la première mesure n'a pas de point de départ
			m.hist.add(start.Unix(), map[string]float64{"cpu": h.CPU, "ram": round1(100 * float64(h.MemUsed) / math.Max(1, float64(h.MemTotal))), "down": math.Round(h.Down / 1000), "up": math.Round(h.Up / 1000), "read": math.Round(h.Read / 1000), "write": math.Round(h.Write / 1000), "players": float64(players)})
		}
		m.mu.Unlock()
		m.alerts(h)
		if time.Since(saved) > time.Minute {
			m.save()
			saved = time.Now()
		}
		select {
		case <-m.app.quit:
			m.save()
			return
		case <-time.After(max(200*time.Millisecond, 2*time.Second-time.Since(start))):
		}
	}
}

// servers mesure chaque serveur, avec les programmes qu'il a lancés.
func (m *Monitor) servers(now time.Time) int {
	a := m.app
	a.mu.Lock()
	runs := map[string]int{}
	for id, l := range a.live {
		if l.Run != nil {
			runs[id] = l.Run.PID
		}
	}
	a.mu.Unlock()
	if len(runs) == 0 {
		return 0
	}
	table := processTable()
	total := 0
	for id, pid := range runs {
		var secs float64
		var rss uint64
		for _, p := range descendantsIn(table, pid) {
			q := &process.Process{Pid: int32(p)}
			if t, err := q.Times(); err == nil {
				secs += t.User + t.System
			}
			if i, err := q.MemoryInfo(); err == nil {
				rss += i.RSS
			}
		}
		a.mu.Lock()
		l := a.lv(id)
		if l.Run != nil && l.Run.PID == pid {
			if !l.cpuAt.IsZero() && secs >= l.cpuPrev {
				l.CPU = round1(math.Min(100, 100*(secs-l.cpuPrev)/now.Sub(l.cpuAt).Seconds()/float64(m.host.Cores)))
			}
			l.cpuPrev, l.cpuAt, l.Mem = secs, now, rss
			n := 0
			if l.Info != nil {
				n = l.Info.Players
			}
			total += n
			l.Hist.add(now.Unix(), map[string]float64{"cpu": l.CPU, "ram": math.Round(float64(rss) / 1e6), "players": float64(n)})
		}
		a.mu.Unlock()
	}
	return total
}

func (m *Monitor) alerts(h HostInfo) {
	var c Config
	m.app.store.read(func(x *Config) { c.Alerts = x.Alerts })
	set := func(key string, on bool, need int, text, end string) {
		m.mu.Lock()
		if on {
			m.high[key]++
		} else {
			m.high[key] = 0
		}
		_, was := m.active[key]
		fire, clear := on && !was && m.high[key] >= need, !on && was
		if fire || (on && was) {
			m.active[key] = text
		}
		if clear {
			delete(m.active, key)
		}
		m.mu.Unlock()
		if fire {
			m.event("warn", "", text)
		} else if clear {
			m.event("ok", "", end)
		}
	}
	set("cpu", c.Alerts.CPU > 0 && h.CPU >= float64(c.Alerts.CPU), 15, fmt.Sprintf("Le processeur dépasse %d %%", c.Alerts.CPU), "Le processeur est redescendu")
	set("ram", c.Alerts.RAM > 0 && 100*float64(h.MemUsed) >= float64(c.Alerts.RAM)*math.Max(1, float64(h.MemTotal)), 5, fmt.Sprintf("La mémoire dépasse %d %%", c.Alerts.RAM), "La mémoire est redescendue")
	for _, d := range h.Disks {
		set("disk"+d.Path, float64(d.Free) < float64(c.Alerts.Disk)*1e9, 1, fmt.Sprintf("Le disque %s est presque plein (moins de %d Go)", d.Path, c.Alerts.Disk), "Le disque "+d.Path+" a de nouveau de la place")
	}
}
