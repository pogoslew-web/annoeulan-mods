package main

import (
	"archive/zip"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"mime"
	"net/http"
	"os"
	"path"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"time"

	"github.com/shirou/gopsutil/v4/disk"
)

// Fichiers : un dossier du PC serveur proposé aux joueurs, et les zips fournis par l'organisation,
// reconnus à leur contenu puis préparés en serveurs. Rien n'est cherché sur internet.

type shared struct {
	Name string `json:"name"`
	Size int64  `json:"size"`
	Game string `json:"game,omitempty"`
	How  string `json:"how,omitempty"`
	Kept bool   `json:"kept,omitempty"` // pas proposé aux joueurs
}

// Teeworlds se joue dans le navigateur : ses programmes ne sont jamais proposés aux joueurs.
func webOnly(name, game string) bool {
	return strings.HasPrefix(game, "teeworlds") || strings.HasPrefix(strings.ToLower(name), "teeworlds")
}

// Prep : préparation des serveurs à partir des zips, un par un.
type Prep struct {
	mu      sync.Mutex
	running bool
	cancel  context.CancelFunc
	game    string
	step    string
	got     int64
	total   int64
	errs    map[string]string
}

func (a *App) shareDir() string {
	d := ""
	a.store.read(func(c *Config) { d = c.Share })
	if d == "" {
		d = filepath.Join(filepath.Dir(a.store.dir), "telechargements")
	}
	return d
}

// ---- reconnaissance d'un zip

type cand struct {
	g   *Game
	pat string
}

// exeIndex : nom du programme → jeux possibles.
func (a *App) exeIndex() func(name string) []cand {
	byName := map[string][]cand{}
	var wild []cand
	for _, id := range a.order {
		g := a.games[id]
		for _, e := range g.candidates() {
			b := strings.ToLower(path.Base(e))
			if strings.ContainsAny(b, "*?") {
				wild = append(wild, cand{g, e})
			} else {
				byName[b] = append(byName[b], cand{g, e})
			}
		}
	}
	return func(name string) []cand {
		name = strings.ToLower(name)
		l := byName[name]
		for _, w := range wild {
			if ok, _ := path.Match(strings.ToLower(path.Base(w.pat)), name); ok {
				l = append(slices.Clone(l), w)
			}
		}
		return l
	}
}

func zipName(e *zip.File) string { return strings.ReplaceAll(e.Name, `\`, "/") }

// zipGames dit quels serveurs se trouvent dans un zip, sans le décompresser.
func (a *App) zipGames(p string) []string {
	z, err := zip.OpenReader(p)
	if err != nil {
		return nil
	}
	defer z.Close()
	seen := map[string]bool{} // fichiers et dossiers, en minuscules
	for _, e := range z.File {
		for n := strings.ToLower(strings.TrimSuffix(zipName(e), "/")); n != "." && n != "/" && n != "" && !seen[n]; n = path.Dir(n) {
			seen[n] = true
		}
	}
	find := a.exeIndex()
	var out []string
	for _, e := range z.File {
		n := zipName(e)
		if strings.HasSuffix(n, "/") {
			continue
		}
		for _, c := range find(path.Base(n)) {
			if slices.Contains(out, c.g.ID) {
				continue
			}
			k := strings.Count(c.pat, "/") + 1
			l := strings.Split(strings.ToLower(n), "/")
			if len(l) < k || len(l)-k > 3 {
				continue
			}
			if ok, _ := path.Match(strings.ToLower(c.pat), strings.Join(l[len(l)-k:], "/")); !ok {
				continue
			}
			root := strings.Join(l[:len(l)-k], "/")
			has := func(m string) bool { return seen[strings.TrimPrefix(path.Join(root, strings.ToLower(m)), "/")] }
			if !slices.ContainsFunc(c.g.Marker, func(m string) bool { return !has(m) }) && !slices.ContainsFunc(c.g.Reject, has) {
				out = append(out, c.g.ID)
			}
		}
	}
	return out
}

type zipSeen struct {
	size  int64
	at    time.Time
	games []string
}
type zipCache struct {
	mu sync.Mutex
	m  map[string]zipSeen
}

// gamesIn garde la réponse tant que le fichier ne change pas.
func (a *App) gamesIn(p string, st os.FileInfo) []string {
	if !strings.EqualFold(filepath.Ext(p), ".zip") {
		return nil
	}
	c := &a.zips
	c.mu.Lock()
	defer c.mu.Unlock()
	if s, ok := c.m[p]; ok && s.size == st.Size() && s.at.Equal(st.ModTime()) {
		return s.games
	}
	if c.m == nil {
		c.m = map[string]zipSeen{}
	}
	s := zipSeen{st.Size(), st.ModTime(), a.zipGames(p)}
	c.m[p] = s
	return s.games
}

// zipList : tous les zips connus, par jeu. Dossier proposé aux joueurs, disques parcourus, et analyse de lan-admin.
func (a *App) zipList() map[string][]string {
	var l []string
	dir := a.shareDir()
	es, _ := os.ReadDir(dir)
	for _, e := range es {
		if e.Type().IsRegular() {
			l = append(l, filepath.Join(dir, e.Name()))
		}
	}
	a.store.read(func(c *Config) { l = append(l, c.Zips...) })
	if d := a.siteDir(); d != "" {
		b, _ := os.ReadFile(filepath.Join(d, "lan-admin", "data", "jeux.json.php"))
		var x struct {
			Games map[string]struct {
				Path string `json:"path"`
			} `json:"games"`
		}
		json.Unmarshal(bytes.TrimPrefix(b, []byte(phpGuard)), &x)
		var more []string
		for _, g := range x.Games {
			more = append(more, filepath.Clean(g.Path))
		}
		slices.Sort(more)
		l = append(l, more...)
	}
	out := map[string][]string{}
	seen := map[string]bool{}
	for _, p := range l {
		if seen[p] || !filepath.IsAbs(p) {
			continue
		}
		seen[p] = true
		st, err := os.Stat(p)
		if err != nil || !st.Mode().IsRegular() {
			continue
		}
		for _, id := range a.gamesIn(p, st) {
			out[id] = append(out[id], p)
		}
	}
	return out
}

// shareList : les fichiers posés directement dans le dossier, sans les sous-dossiers.
func (a *App) shareList() []shared {
	out := []shared{}
	dir := a.shareDir()
	l, _ := os.ReadDir(dir)
	for _, e := range l {
		n := e.Name()
		if !e.Type().IsRegular() || strings.HasPrefix(n, ".") || strings.EqualFold(filepath.Ext(n), ".part") || strings.EqualFold(n, "desktop.ini") || strings.EqualFold(n, "thumbs.db") {
			continue
		}
		i, err := e.Info()
		if err != nil {
			continue
		}
		s := shared{Name: n, Size: i.Size()}
		for _, id := range a.gamesIn(filepath.Join(dir, n), i) {
			if g := a.games[id]; g.Steam == nil { // un serveur dédié seul ne sert pas aux joueurs
				s.Game, s.How = id, g.How
				break
			}
		}
		if s.Kept = webOnly(n, s.Game); s.Kept {
			s.How = "Pas proposé aux joueurs : Teeworlds se joue dans le navigateur"
		}
		out = append(out, s)
	}
	return out
}

// playerFiles : ce que les joueurs peuvent télécharger.
func (a *App) playerFiles() []shared {
	return slices.DeleteFunc(a.shareList(), func(s shared) bool { return s.Kept })
}

func (a *App) serveShare(w http.ResponseWriter, r *http.Request) {
	n := r.PathValue("name")
	if !slices.ContainsFunc(a.playerFiles(), func(s shared) bool { return s.Name == n }) {
		http.Error(w, "Ce fichier n'est plus proposé", 404)
		return
	}
	f, err := os.Open(filepath.Join(a.shareDir(), n))
	if err != nil {
		http.Error(w, "Fichier illisible", 404)
		return
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil {
		http.Error(w, "Fichier illisible", 404)
		return
	}
	w.Header().Set("Content-Type", "application/octet-stream")
	w.Header().Set("Content-Disposition", mime.FormatMediaType("attachment", map[string]string{"filename": n}))
	http.ServeContent(w, r, "", st.ModTime(), f) // reprise possible
}

type job struct{ game, zip string }

// prepare décompresse les zips l'un après l'autre et ajoute les serveurs au catalogue.
func (a *App) prepare(jobs []job) error {
	f := &a.prep
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.running {
		return bad("Une préparation est déjà en cours")
	}
	root := filepath.Join(a.shareDir(), "serveurs")
	if err := os.MkdirAll(root, 0o755); err != nil {
		return bad("Impossible d'écrire dans " + root)
	}
	ctx, cancel := context.WithCancel(context.Background())
	f.running, f.cancel, f.errs = true, cancel, map[string]string{}
	f.game, f.step, f.got, f.total = jobs[0].game, "Lecture du zip", 0, 0
	go func() {
		defer cancel()
		for _, j := range jobs {
			g := a.games[j.game]
			f.set(g.ID, "Lecture du zip", 0, 0)
			err := a.unpack(ctx, g, j.zip, filepath.Join(root, g.ID))
			if ctx.Err() != nil {
				break
			}
			if err != nil {
				f.mu.Lock()
				f.errs[g.ID] = err.Error()
				f.mu.Unlock()
				a.mon.event("error", "", g.Name+" : "+err.Error())
			} else {
				a.mon.event("ok", "", g.Name+" : serveur prêt")
			}
		}
		f.mu.Lock()
		f.running, f.game = false, ""
		f.mu.Unlock()
	}()
	return nil
}

func (f *Prep) set(game, step string, got, total int64) {
	f.mu.Lock()
	f.game, f.step, f.got, f.total = game, step, got, total
	f.mu.Unlock()
}

type counter struct {
	f *Prep
	n int64
}

func (c *counter) Write(b []byte) (int, error) {
	c.n += int64(len(b))
	c.f.mu.Lock()
	c.f.got = c.n
	c.f.mu.Unlock()
	return len(b), nil
}

type ctxReader struct {
	ctx context.Context
	r   io.Reader
}

func (c ctxReader) Read(b []byte) (int, error) {
	if c.ctx.Err() != nil {
		return 0, c.ctx.Err()
	}
	return c.r.Read(b)
}

// unpack décompresse une seule fois ; le serveur garde ensuite ses réglages dans ce dossier.
func (a *App) unpack(ctx context.Context, g *Game, src, dst string) error {
	reg := func(d string) error {
		return a.store.edit(func(c *Config) error { addInstall(c, g.ID, d); return nil })
	}
	if _, err := os.Stat(dst); err == nil {
		if d := g.locate(dst); d != "" && within(dst, d) {
			return reg(d)
		}
		return errors.New("le dossier " + dst + " existe mais le serveur n'y est pas : renomme-le, puis recommence")
	}
	z, err := zip.OpenReader(src)
	if err != nil {
		return errors.New("le zip est illisible ou incomplet : copie-le de nouveau")
	}
	defer z.Close()
	var total int64
	for _, e := range z.File {
		if e.Flags&1 != 0 {
			return errors.New("le zip a un mot de passe : décompresse-le toi-même, puis choisis son dossier")
		}
		if e.Method != zip.Store && e.Method != zip.Deflate {
			return errors.New("ce zip a une compression que le panneau ne lit pas : décompresse-le toi-même, puis choisis son dossier")
		}
		total += int64(e.UncompressedSize64)
	}
	if u, err := disk.Usage(filepath.Dir(dst)); err == nil && int64(u.Free) < total+(1<<30) {
		return errors.New("pas assez de place sur le disque : choisis un autre dossier dans la page Fichiers")
	}
	a.prep.set(g.ID, "Décompression", 0, total)
	tmp := dst + ".part"
	os.RemoveAll(tmp) // seulement notre dossier de travail
	c := &counter{f: &a.prep}
	for _, e := range z.File {
		n := filepath.FromSlash(zipName(e))
		if !filepath.IsLocal(n) || strings.HasPrefix(e.Name, "__MACOSX/") || (!e.Mode().IsRegular() && !e.Mode().IsDir()) {
			continue
		}
		p := filepath.Join(tmp, n)
		if e.Mode().IsDir() || strings.HasSuffix(zipName(e), "/") {
			if err := os.MkdirAll(p, 0o755); err != nil {
				return err
			}
			continue
		}
		if err := extract(ctx, e, p, c); err != nil {
			os.RemoveAll(tmp)
			return err
		}
	}
	if g.locate(tmp) == "" {
		os.RemoveAll(tmp)
		return errors.New("décompressé, mais le serveur est introuvable")
	}
	for i := 0; ; i++ { // un antivirus peut garder un fichier ouvert un instant
		if err = os.Rename(tmp, dst); err == nil {
			break
		}
		if i == 10 {
			return errors.New("Windows bloque le dossier décompressé, recommence")
		}
		time.Sleep(time.Second)
	}
	return reg(g.locate(dst))
}

func within(root, p string) bool {
	r, err := filepath.Rel(root, p)
	return err == nil && filepath.IsLocal(r)
}

func extract(ctx context.Context, e *zip.File, p string, c io.Writer) error {
	if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
		return err
	}
	in, err := e.Open()
	if err != nil {
		return err
	}
	defer in.Close()
	mode := os.FileMode(0o644)
	if e.Mode()&0o111 != 0 {
		mode = 0o755
	}
	out, err := os.OpenFile(p, os.O_CREATE|os.O_TRUNC|os.O_WRONLY, mode)
	if err != nil {
		return err
	}
	_, err = io.Copy(io.MultiWriter(out, c), ctxReader{ctx, in})
	if e := out.Close(); err == nil {
		err = e
	}
	if err != nil && ctx.Err() == nil {
		return errors.New("décompression impossible (disque plein ?)")
	}
	return err
}

// installed : jeux dont le programme du serveur est bien là.
func (a *App) installed() map[string]bool {
	m := map[string]bool{}
	a.store.read(func(c *Config) {
		for id, l := range c.Installs {
			g := a.games[id]
			m[id] = g != nil && slices.ContainsFunc(l, func(d string) bool { return g.findExe(d) != "" })
		}
	})
	return m
}

func (a *App) shareRoutes(api func(string, int, func(*http.Request) (any, error))) {
	api("GET /api/share", admin, func(r *http.Request) (any, error) {
		loc := isLocal(r)
		type source struct {
			Name string `json:"name"`
			Path string `json:"path,omitempty"`
		}
		type row struct {
			ID    string   `json:"id"`
			Name  string   `json:"name"`
			State string   `json:"state"` // missing, zip, ready
			Need  string   `json:"need,omitempty"`
			Error string   `json:"error,omitempty"`
			Zips  []source `json:"zips,omitempty"`
		}
		ready, zips := a.installed(), a.zipList()
		f := &a.prep
		f.mu.Lock()
		defer f.mu.Unlock()
		rows := []row{}
		for _, id := range a.order {
			g := a.games[id]
			if g.Kind != "dedicated" {
				continue
			}
			x := row{ID: id, Name: g.Name, State: "missing", Error: f.errs[id]}
			for _, p := range zips[id] {
				s := source{Name: filepath.Base(p)}
				if loc {
					s.Path = p
				}
				x.Zips = append(x.Zips, s)
			}
			if ready[id] {
				x.State = "ready"
			} else if len(x.Zips) > 0 {
				x.State = "zip"
			} else {
				x.Need = g.Install
			}
			rows = append(rows, x)
		}
		return map[string]any{"dir": a.shareDir(), "files": a.shareList(), "games": rows, "running": f.running, "game": f.game, "step": f.step, "got": f.got, "total": f.total}, nil
	})
	api("POST /api/local/prepare", local, func(r *http.Request) (any, error) {
		var in struct {
			Game, Zip string
			Stop      bool
		}
		if err := body(r, &in); err != nil {
			return nil, err
		}
		if in.Stop {
			a.prep.mu.Lock()
			if a.prep.cancel != nil {
				a.prep.cancel()
			}
			a.prep.mu.Unlock()
			return nil, nil
		}
		if in.Game != "" {
			g := a.games[in.Game]
			if g == nil || g.Kind != "dedicated" {
				return nil, bad("Jeu inconnu")
			}
			p := filepath.Clean(in.Zip)
			st, err := os.Stat(p)
			if !filepath.IsAbs(p) || err != nil || !st.Mode().IsRegular() || !strings.EqualFold(filepath.Ext(p), ".zip") {
				return nil, bad("Choisis un fichier .zip")
			}
			if !slices.Contains(a.gamesIn(p, st), g.ID) {
				return nil, bad("Le serveur de " + g.Name + " n'est pas dans ce zip. Il faut le fichier " + strings.Join(g.candidates()[:min(2, len(g.candidates()))], " ou ") + ".")
			}
			return nil, a.prepare([]job{{g.ID, p}})
		}
		ready, zips := a.installed(), a.zipList()
		var jobs []job
		for _, id := range a.order {
			if l := zips[id]; len(l) > 0 && !ready[id] {
				jobs = append(jobs, job{id, l[0]})
			}
		}
		if len(jobs) == 0 {
			return nil, bad("Aucun nouveau zip à préparer")
		}
		return nil, a.prepare(jobs)
	})
	api("POST /api/local/share", local, func(r *http.Request) (any, error) {
		var in struct {
			Dir  string
			Open bool
		}
		if err := body(r, &in); err != nil {
			return nil, err
		}
		if in.Open {
			d := a.shareDir()
			if err := os.MkdirAll(d, 0o755); err != nil {
				return nil, bad("Impossible d'ouvrir " + d)
			}
			openFolder(d)
			return nil, nil
		}
		d := filepath.Clean(in.Dir)
		if st, err := os.Stat(d); !filepath.IsAbs(d) || err != nil || !st.IsDir() {
			return nil, bad("Choisis un dossier qui existe")
		}
		if filepath.Dir(d) == d {
			return nil, bad("Choisis un dossier, pas un disque entier : tout ce qu'il contient est proposé aux joueurs")
		}
		if within(d, a.store.dir) || within(a.store.dir, d) {
			return nil, bad("Ce dossier contient les réglages du panneau : choisis-en un autre")
		}
		a.prep.mu.Lock()
		defer a.prep.mu.Unlock()
		if a.prep.running {
			return nil, bad("Attends la fin de la préparation")
		}
		if err := a.store.edit(func(c *Config) error { c.Share = d; return nil }); err != nil {
			return nil, err
		}
		a.linkSite()
		return nil, nil
	})
}
