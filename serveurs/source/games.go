package main

import (
	"archive/zip"
	"bytes"
	"embed"
	"encoding/binary"
	"encoding/json"
	"encoding/xml"
	"fmt"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"runtime"
	"slices"
	"sort"
	"strconv"
	"strings"
	"sync"
	"text/template"
	"time"
	"unicode/utf16"

	"serveurs-annoeulan/query"
)

//go:embed games/jeux.json
var gamesFS embed.FS

type Option struct {
	V     string `json:"v"`
	Label string `json:"label"`
}
type Setting struct {
	Key      string   `json:"key"`
	Label    string   `json:"label"`
	Type     string   `json:"type"`
	Default  any      `json:"default"`
	Min      int      `json:"min"`
	Max      int      `json:"max"`
	Options  []Option `json:"options,omitempty"`
	Help     string   `json:"help,omitempty"`
	Advanced bool     `json:"advanced,omitempty"`
	Local    bool     `json:"local,omitempty"`  // modifiable seulement sur le PC serveur
	Live     string   `json:"live,omitempty"`   // commande qui applique le réglage pendant la partie
	Reload   bool     `json:"reload,omitempty"` // la carte doit être rechargée ensuite (les joueurs restent connectés)
	Pattern  string   `json:"pattern,omitempty"`
	Scan     string   `json:"scan,omitempty"`
	Exclude  string   `json:"exclude,omitempty"`
	Required string   `json:"required,omitempty"`
}
type Port struct {
	Key      string `json:"key"`
	Label    string `json:"label"`
	Default  int    `json:"default"`
	Proto    string `json:"proto"`
	Offset   string `json:"offset,omitempty"` // « port+1 » : suit un autre port
	Advanced bool   `json:"advanced,omitempty"`
	Fixed    bool   `json:"fixed,omitempty"`
	Lan      int    `json:"lan,omitempty"` // dernier port que le jeu regarde dans sa liste « Réseau local » (Teeworlds : 8303 à 8310)
}
type ZipScan struct {
	Files string `json:"files"`
	Inner string `json:"inner"`
}
type MapScan struct {
	Files   []string          `json:"files,omitempty"`
	Zip     *ZipScan          `json:"zip,omitempty"`
	Tree    string            `json:"tree,omitempty"`
	Ext     string            `json:"ext,omitempty"`
	Keep    string            `json:"keep,omitempty"`
	Exclude string            `json:"exclude,omitempty"`
	Default []string          `json:"default,omitempty"`
	Names   map[string]string `json:"names,omitempty"`   // fichier → nom montré dans le jeu
	Preview string            `json:"preview,omitempty"` // « teeworlds » : aperçu dessiné depuis le fichier de la carte
}
type File struct {
	Path   string   `json:"path"`
	At     string   `json:"at,omitempty"`   // "" dossier du jeu, "exe" dossier du programme, "data" dossier du panneau
	Mode   string   `json:"mode,omitempty"` // "" texte, "ini", "properties", "xml"
	Source []string `json:"source,omitempty"`
	Clear  []string `json:"clear,omitempty"`
	Backup bool     `json:"backup,omitempty"`
	When   string   `json:"when,omitempty"`
	Text   string   `json:"text"`
}
type Commands struct {
	Stop string `json:"stop,omitempty"`
	Map  string `json:"map,omitempty"`
	Say  string `json:"say,omitempty"`
	Kick string `json:"kick,omitempty"`
	Next string `json:"next,omitempty"`
	// Broadcast : message en grand au milieu de l'écran (sinon Say) ; Team : {{.id}} {{.team}}, -1 spectateur
	Broadcast string `json:"broadcast,omitempty"`
	Team      string `json:"team,omitempty"`
	Reload    string `json:"reload,omitempty"` // recharge la carte, après un réglage « reload »
	Slay      string `json:"slay,omitempty"`   // tue le joueur {{.v}} dans la partie (il réapparaît)
	Players   *struct {
		Cmd string `json:"cmd"`
		Re  string `json:"re"`
		Bot string `json:"bot,omitempty"`
		re  *regexp.Regexp
	} `json:"players,omitempty"`
}
type Game struct {
	ID       string   `json:"id"`
	Name     string   `json:"name"`
	Kind     string   `json:"kind"` // dedicated ou host
	Year     int      `json:"year"`
	Players  int      `json:"players"`
	Level    string   `json:"level,omitempty"` // tested, documented, check
	About    string   `json:"about,omitempty"`
	Install  string   `json:"install,omitempty"`
	Notes    []string `json:"notes,omitempty"`
	JoinText string   `json:"joinText,omitempty"`
	Join     string   `json:"join,omitempty"`
	Steam    *struct {
		App int `json:"app"`
	} `json:"steam,omitempty"` // serveur dédié fourni à part du jeu
	How     string   `json:"how,omitempty"` // aide pour le joueur qui a téléchargé le zip
	Net     string   `json:"net,omitempty"` // sans internet : yes, steam, maybe, no
	NetNote string   `json:"netNote,omitempty"`
	Exe     []string `json:"exe,omitempty"`
	Linux   []string `json:"linux,omitempty"`
	Marker  []string `json:"marker,omitempty"`
	Reject  []string `json:"reject,omitempty"`
	Cwd     string   `json:"cwd,omitempty"`
	Java    bool     `json:"java,omitempty"`
	Single  bool     `json:"single,omitempty"` // une seule partie à la fois par dossier
	Visible bool     `json:"visible,omitempty"`
	Console bool     `json:"console,omitempty"` // a besoin d'une vraie console Windows
	Stdin   bool     `json:"stdin,omitempty"`
	Bind    bool     `json:"bind,omitempty"`
	Ascii   bool     `json:"ascii,omitempty"`
	LogFile string   `json:"logfile,omitempty"`
	Ports   []Port   `json:"ports,omitempty"`
	Query   *struct {
		Proto string `json:"proto"`
		Port  string `json:"port"`
	} `json:"query,omitempty"`
	Control *struct {
		Type string `json:"type"`
		Port string `json:"port"`
		Gap  int    `json:"gap"`
	} `json:"control,omitempty"`
	Settings []Setting `json:"settings,omitempty"`
	Maps     *MapScan  `json:"maps,omitempty"`
	CmdHelp  []struct {
		G string `json:"g"` // groupe
		C string `json:"c"` // commande
		A string `json:"a"` // arguments
		D string `json:"d"` // explication
	} `json:"cmdHelp,omitempty"`
	Args  []string `json:"args,omitempty"`
	Files []File   `json:"files,omitempty"`
	Cmd   Commands `json:"cmd"`
	Links []struct {
		Label string `json:"label"`
		Port  string `json:"port"`
	} `json:"links,omitempty"`
	Actions []struct {
		Label string `json:"label"`
		Cmd   string `json:"cmd"`
	} `json:"actions,omitempty"`
	StopWait  int  `json:"stopWait,omitempty"`
	StartWait int  `json:"startWait,omitempty"`
	Custom    bool `json:"custom,omitempty"`
	// Retired : plus proposé (Teeworlds en .exe, remplacé par Teeworlds web). La fiche reste, pour reconnaître ses zips.
	Retired bool `json:"retired,omitempty"`
}

func (g *Game) setting(k string) *Setting {
	for i := range g.Settings {
		if g.Settings[i].Key == k {
			return &g.Settings[i]
		}
	}
	return nil
}

var funcs = template.FuncMap{
	"rotation": func(first string, rest []string) []string {
		out := []string{first}
		for _, m := range rest {
			if m != first && !slices.Contains(out, m) {
				out = append(out, m)
			}
		}
		return out
	},
	"next":  func(i, n int) int { return (i + 1) % n },
	"mul":   func(a, b int) int { return a * b },
	"short": func(s string) string { return s[:min(8, len(s))] },
	"xml":   func(s string) string { var b bytes.Buffer; xml.EscapeText(&b, []byte(s)); return b.String() },
}

func render(text string, vars map[string]any) (string, error) {
	if !strings.Contains(text, "{{") {
		return text, nil
	}
	t, err := template.New("").Funcs(funcs).Option("missingkey=error").Parse(text)
	if err != nil {
		return "", err
	}
	var b strings.Builder
	err = t.Execute(&b, vars)
	return b.String(), err
}

// loadGames lit les fiches intégrées puis celles du dossier « jeux » ; les erreurs n'empêchent pas de démarrer.
func loadGames(extra string) (map[string]*Game, []string, []string) {
	games, order, errs := map[string]*Game{}, []string{}, []string{}
	add := func(b []byte, from string, custom bool) {
		var l []*Game
		b = bytes.TrimSpace(bytes.TrimPrefix(b, []byte("\xef\xbb\xbf")))
		if bytes.HasPrefix(b, []byte("{")) {
			b = append(append([]byte("["), b...), ']')
		}
		if err := json.Unmarshal(b, &l); err != nil {
			errs = append(errs, from+" : "+err.Error())
			return
		}
		for _, g := range l {
			if err := g.check(); err != nil {
				errs = append(errs, from+" : "+err.Error())
				continue
			}
			g.Custom = custom
			if games[g.ID] == nil && !g.Retired {
				order = append(order, g.ID)
			}
			games[g.ID] = g
		}
	}
	b, _ := gamesFS.ReadFile("games/jeux.json")
	add(b, "jeux.json", false)
	l, _ := filepath.Glob(filepath.Join(extra, "*.json"))
	sort.Strings(l)
	for _, f := range l {
		if b, err := os.ReadFile(f); err == nil {
			add(b, filepath.Base(f), true)
		}
	}
	sort.SliceStable(order, func(i, j int) bool {
		return fold(strings.ToLower(games[order[i]].Name)) < fold(strings.ToLower(games[order[j]].Name))
	})
	return games, order, errs
}

var reID = regexp.MustCompile(`^[a-z0-9_-]{2,30}$`)

func (g *Game) check() error {
	if !reID.MatchString(g.ID) || g.Name == "" {
		return fmt.Errorf("fiche sans nom ou identifiant incorrect (%q)", g.ID)
	}
	if g.Kind == "host" {
		return nil
	}
	fail := func(f string, a ...any) error { return fmt.Errorf(g.Name+" : "+f, a...) }
	if len(g.Exe) == 0 || len(g.Ports) == 0 {
		return fail("il manque le programme ou les ports")
	}
	ports := map[string]bool{}
	for _, p := range g.Ports {
		ports[p.Key] = true
	}
	if g.Query != nil && (!query.Known(g.Query.Proto) || !ports[g.Query.Port]) {
		return fail("interrogation incorrecte")
	}
	if g.Control != nil && !slices.Contains([]string{"rcon", "quake", "econ", "gbx", "stdin"}, g.Control.Type) {
		return fail("commande incorrecte")
	}
	if p := g.Cmd.Players; p != nil {
		var err error
		if p.re, err = regexp.Compile("(?m)" + p.Re); err != nil {
			return fail("liste des joueurs : %v", err)
		}
	}
	for _, s := range g.Settings {
		if s.Pattern != "" {
			if _, err := regexp.Compile(s.Pattern); err != nil {
				return fail("%s : %v", s.Key, err)
			}
		}
	}
	// Un essai avec les valeurs par défaut trouve les erreurs de modèle tout de suite
	v := g.vars(&Server{ID: "essai", Secret: "essaiessai", Settings: map[string]any{}, Ports: map[string]int{}}, "/x", "x", "/d", "127.0.0.1")
	for _, a := range g.Args {
		if _, err := render(a, v); err != nil {
			return fail("%v", err)
		}
	}
	for _, f := range g.Files {
		for _, t := range append([]string{f.Path, f.When, f.Text}, f.Source...) {
			if _, err := render(t, v); err != nil {
				return fail("%v", err)
			}
		}
	}
	return nil
}

// ---- valeurs des réglages

const accents = "àâäáãåçéèêëíìîïñóòôöõúùûüýÿÀÂÄÁÃÅÇÉÈÊËÍÌÎÏÑÓÒÔÖÕÚÙÛÜÝ"
const plain = "aaaaaaceeeeiiiinooooouuuuyyAAAAAACEEEEIIIINOOOOOUUUUY"

func fold(s string) string {
	a := []rune(accents)
	s = strings.NewReplacer("œ", "oe", "Œ", "OE", "æ", "ae", "Æ", "AE", "’", "'", "–", "-", "—", "-").Replace(s)
	return strings.Map(func(r rune) rune {
		if r < 128 {
			return r
		}
		if i := slices.Index(a, r); i >= 0 {
			return rune(plain[i])
		}
		return -1
	}, s)
}

// safeText retire tout ce qui pourrait sortir d'une ligne de configuration.
func safeText(s string, n int) string {
	s = strings.Map(func(r rune) rune {
		if r < 32 || r == 127 || strings.ContainsRune("\"\\;%$`<>|^{}", r) || r == 0x2028 || r == 0x2029 {
			return -1
		}
		return r
	}, s)
	s = strings.TrimSpace(s)
	if r := []rune(s); n > 0 && len(r) > n {
		s = strings.TrimSpace(string(r[:n]))
	}
	return s
}

var rePass = regexp.MustCompile(`^[A-Za-z0-9_.-]{0,30}$`)
var reMap = regexp.MustCompile(`^[\p{L}0-9_][\p{L}0-9_./ ()'&+,\[\]!-]{0,120}$`)

func goodMap(m string) bool { return reMap.MatchString(m) && !strings.Contains(m, "..") }

func toInt(v any) (int, bool) {
	switch t := v.(type) {
	case float64:
		return int(t), t == float64(int(t))
	case int:
		return t, true
	case string:
		n, err := strconv.Atoi(strings.TrimSpace(t))
		return n, err == nil
	}
	return 0, false
}

func toList(v any) []string {
	switch t := v.(type) {
	case []string:
		return t
	case []any:
		l := []string{}
		for _, x := range t {
			if s, ok := x.(string); ok {
				l = append(l, s)
			}
		}
		return l
	}
	return []string{}
}

func (s *Setting) normalize(v any, scanned []Option) (any, error) {
	bad := func(m string) (any, error) { return nil, fmt.Errorf("%s : %s", s.Label, m) }
	str, _ := v.(string)
	switch s.Type {
	case "bool":
		b, ok := v.(bool)
		if !ok {
			return bad("oui ou non attendu")
		}
		return b, nil
	case "int":
		n, ok := toInt(v)
		if !ok || n < s.Min || (s.Max > 0 && n > s.Max) {
			return bad(fmt.Sprintf("un nombre de %d à %d", s.Min, s.Max))
		}
		return n, nil
	case "select":
		if slices.ContainsFunc(append(slices.Clone(s.Options), scanned...), func(o Option) bool { return o.V == str }) {
			return str, nil
		}
		return bad("choix inconnu")
	case "map":
		if !goodMap(str) {
			return bad("nom de carte incorrect")
		}
		return str, nil
	case "maps":
		l := toList(v)
		if len(l) > 100 || slices.ContainsFunc(l, func(m string) bool { return !goodMap(m) }) {
			return bad("liste incorrecte")
		}
		return l, nil
	case "password":
		if !rePass.MatchString(str) {
			return bad("lettres sans accent, chiffres, point et tirets seulement (30 au plus)")
		}
		return str, nil
	case "area":
		str = strings.ReplaceAll(str, "\r", "")
		if len(str) > 8000 || strings.ContainsRune(str, 0) {
			return bad("texte trop long")
		}
		return str, nil
	}
	if s.Local { // chemins et options : saisis sur le PC serveur
		str = strings.TrimSpace(strings.Map(func(r rune) rune {
			if r < 32 || r == '"' {
				return -1
			}
			return r
		}, str))
	} else {
		str = safeText(str, max(s.Max, 0))
	}
	if s.Pattern != "" && !regexp.MustCompile(s.Pattern).MatchString(str) {
		return bad("caractères non autorisés")
	}
	if s.Key == "name" && str == "" {
		return bad("il faut un nom")
	}
	return str, nil
}

func (s *Setting) zero() any {
	switch s.Type {
	case "bool":
		b, _ := s.Default.(bool)
		return b
	case "int":
		n, _ := toInt(s.Default)
		return n
	case "maps":
		return toList(s.Default)
	}
	x, _ := s.Default.(string)
	return x
}

// oneIP : le serveur de ce jeu n'écoute que sur l'adresse donnée au lancement.
func (g *Game) oneIP() bool {
	return slices.ContainsFunc(g.Args, func(x string) bool { return strings.Contains(x, "{{.ip}}") })
}

func (g *Game) vars(s *Server, root, exe, dir, ip string) map[string]any {
	v := map[string]any{"id": s.ID, "root": root, "exe": filepath.Base(exe), "dir": filepath.ToSlash(dir), "ip": ip, "secret": s.Secret}
	for i := range g.Settings {
		st := &g.Settings[i]
		x, ok := s.Settings[st.Key]
		if ok {
			if n, err := st.normalize(x, []Option{{V: fmt.Sprint(x)}}); err == nil {
				x = n
			} else {
				ok = false
			}
		}
		if !ok {
			x = st.zero()
		}
		if str, is := x.(string); is && g.Ascii && st.Type == "text" && !st.Local {
			x = fold(str)
		}
		v[st.Key] = x
	}
	for k, p := range g.ports(s) {
		v[k] = p
	}
	return v
}

func (g *Game) ports(s *Server) map[string]int {
	out := map[string]int{}
	for _, p := range g.Ports {
		out[p.Key] = p.Default
		if n := s.Ports[p.Key]; n > 0 && !p.Fixed {
			out[p.Key] = n
		}
	}
	for _, p := range g.Ports {
		if base, off, ok := strings.Cut(p.Offset, "+"); ok {
			n, _ := strconv.Atoi(off)
			out[p.Key] = out[base] + n
		}
	}
	return out
}

// ---- dossiers de jeux

func (g *Game) candidates() []string {
	if runtime.GOOS != "windows" {
		return append(slices.Clone(g.Linux), g.Exe...)
	}
	return g.Exe
}

// findExe donne le programme du serveur dans ce dossier, ou "".
func (g *Game) findExe(root string) string {
	if root == "" {
		return ""
	}
	for _, m := range g.Marker {
		if _, err := os.Stat(filepath.Join(root, filepath.FromSlash(m))); err != nil {
			return ""
		}
	}
	for _, m := range g.Reject {
		if _, err := os.Stat(filepath.Join(root, filepath.FromSlash(m))); err == nil {
			return ""
		}
	}
	for _, e := range g.candidates() {
		l, _ := filepath.Glob(filepath.Join(globEscape(root), filepath.FromSlash(e)))
		for _, f := range l {
			if st, err := os.Stat(f); err == nil && !st.IsDir() {
				return f
			}
		}
	}
	return ""
}

func globEscape(s string) string {
	if runtime.GOOS == "windows" {
		return strings.ReplaceAll(s, "[", "[[]")
	}
	return regexp.MustCompile(`[\[*?\\]`).ReplaceAllString(s, `\$0`)
}

// locate accepte aussi un dossier choisi un peu trop haut ou trop bas.
func (g *Game) locate(dir string) string {
	dir = filepath.Clean(dir)
	for d, i := dir, 0; i < 4; i++ {
		if g.findExe(d) != "" {
			return d
		}
		up := filepath.Dir(d)
		if up == d {
			break
		}
		d = up
	}
	level := []string{dir}
	for range 3 {
		var next []string
		for _, d := range level {
			l, _ := os.ReadDir(d)
			for _, e := range l {
				if e.IsDir() && len(next) < 2000 {
					p := filepath.Join(d, e.Name())
					if g.findExe(p) != "" {
						return p
					}
					next = append(next, p)
				}
			}
		}
		level = next
	}
	return ""
}

type mapCache struct {
	at time.Time
	l  []string
}

var mapsMu sync.Mutex
var mapsSeen = map[string]mapCache{}

func (g *Game) maps(root string) []string {
	if g.Maps == nil {
		return []string{}
	}
	key := g.ID + "|" + root
	mapsMu.Lock()
	c, ok := mapsSeen[key]
	mapsMu.Unlock()
	if ok && time.Since(c.at) < 30*time.Second {
		return c.l
	}
	m := g.Maps
	set := map[string]string{}
	ex := regexp.MustCompile("(?i)" + m.Exclude)
	add := func(n string) {
		if (m.Exclude == "" || !ex.MatchString(n)) && goodMap(n) {
			if _, dup := set[strings.ToLower(n)]; !dup {
				set[strings.ToLower(n)] = n
			}
		}
	}
	if root != "" {
		for _, p := range m.Files {
			for _, f := range globAll(root, p) {
				if m.Keep != "" {
					f = filepath.ToSlash(f)
					if i := strings.LastIndex(strings.ToLower(f), "/"+strings.ToLower(m.Keep)+"/"); i >= 0 {
						add(strings.ToLower(f[i+1:]))
					}
					continue
				}
				add(strings.TrimSuffix(filepath.Base(f), filepath.Ext(path.Base(p))))
			}
		}
		if m.Zip != nil {
			for _, f := range globAll(root, m.Zip.Files) {
				z, err := zip.OpenReader(f)
				if err != nil {
					continue
				}
				for _, e := range z.File {
					if ok, _ := path.Match(strings.ToLower(m.Zip.Inner), strings.ToLower(e.Name)); ok {
						add(strings.TrimSuffix(path.Base(e.Name), path.Ext(e.Name)))
					}
				}
				z.Close()
			}
		}
		if m.Tree != "" {
			base := filepath.Join(root, filepath.FromSlash(m.Tree))
			filepath.WalkDir(base, func(p string, d fs.DirEntry, err error) error {
				if err == nil && !d.IsDir() && strings.EqualFold(filepath.Ext(p), m.Ext) {
					r, _ := filepath.Rel(base, p)
					add(strings.TrimSuffix(filepath.ToSlash(r), filepath.Ext(r)))
				}
				return nil
			})
		}
	}
	l := []string{}
	for _, n := range set {
		l = append(l, n)
	}
	if len(l) == 0 {
		l = append(l, m.Default...)
	}
	sort.Slice(l, func(i, j int) bool { return strings.ToLower(l[i]) < strings.ToLower(l[j]) })
	mapsMu.Lock()
	if len(mapsSeen) > 200 {
		clear(mapsSeen)
	}
	mapsSeen[key] = mapCache{time.Now(), l}
	mapsMu.Unlock()
	return l
}

// globAll : comme Glob, avec « ** » (tous les sous-dossiers) et « / » final (dossiers seulement).
func globAll(root, pattern string) []string {
	dirs := strings.HasSuffix(pattern, "/")
	pattern = strings.TrimSuffix(pattern, "/")
	var l []string
	if before, after, ok := strings.Cut(pattern, "**/"); ok {
		tops, _ := filepath.Glob(filepath.Join(globEscape(root), filepath.FromSlash(before)))
		for _, top := range tops {
			filepath.WalkDir(top, func(p string, d fs.DirEntry, err error) error {
				if err == nil && !d.IsDir() {
					if ok, _ := path.Match(strings.ToLower(after), strings.ToLower(d.Name())); ok {
						l = append(l, p)
					}
				}
				return nil
			})
		}
		return l
	}
	all, _ := filepath.Glob(filepath.Join(globEscape(root), filepath.FromSlash(pattern)))
	for _, f := range all {
		if st, err := os.Stat(f); err == nil && st.IsDir() == dirs {
			l = append(l, f)
		}
	}
	return l
}

func (g *Game) scanOptions(s *Setting, root string) []Option {
	l := []Option{}
	if s.Scan == "" || root == "" {
		return l
	}
	ex := regexp.MustCompile("(?i)" + s.Exclude)
	for _, f := range globAll(root, s.Scan) {
		n := filepath.Base(f)
		if (s.Exclude != "" && ex.MatchString(n)) || !goodMap(n) || slices.ContainsFunc(s.Options, func(o Option) bool { return o.V == n }) {
			continue
		}
		l = append(l, Option{n, n})
	}
	return l
}

// ---- fichiers de configuration

func (g *Game) writeFiles(v map[string]any, root, exe, dir string) error {
	for _, f := range g.Files {
		if f.When != "" {
			if w, err := render(f.When, v); err != nil {
				return err
			} else if w == "" {
				continue
			}
		}
		base := map[string]string{"": root, "exe": filepath.Dir(exe), "data": dir}[f.At]
		p, err := render(f.Path, v)
		if err != nil {
			return err
		}
		text, err := render(f.Text, v)
		if err != nil {
			return err
		}
		if err = f.write(filepath.Join(base, filepath.FromSlash(p)), text, base, v); err != nil {
			return fmt.Errorf("fichier %s : %w", p, err)
		}
	}
	return nil
}

func (f *File) write(dst, text, base string, v map[string]any) error {
	old, errOld := os.ReadFile(dst)
	if f.Backup && errOld == nil {
		if _, err := os.Stat(dst + ".avant-annoeulan"); err != nil {
			if err = os.WriteFile(dst+".avant-annoeulan", old, 0o644); err != nil {
				return err
			}
		}
	}
	if f.Mode == "xml" {
		errOld = os.ErrNotExist // toujours refait à partir du modèle du jeu
	}
	if f.Mode != "" && errOld != nil && len(f.Source) > 0 {
		for _, s := range f.Source {
			s, err := render(s, v)
			if err != nil {
				return err
			}
			if old, errOld = os.ReadFile(filepath.Join(base, filepath.FromSlash(s))); errOld == nil {
				break
			}
		}
		if errOld != nil {
			return fmt.Errorf("modèle introuvable (%s)", strings.Join(f.Source, ", "))
		}
	}
	out := []byte(text)
	switch f.Mode {
	case "":
		if runtime.GOOS == "windows" {
			out = []byte(strings.ReplaceAll(text, "\n", "\r\n"))
		}
	case "ini", "properties":
		out = mergeINI(old, text, f.Clear, f.Mode == "properties")
	case "xml":
		s := string(old)
		for _, l := range strings.Split(text, "\n") {
			k, val, ok := strings.Cut(l, "=")
			if !ok {
				continue
			}
			var err error
			if s, err = xmlSet(s, k, val); err != nil {
				return err
			}
		}
		out = []byte(s)
	}
	if err := os.MkdirAll(filepath.Dir(dst), 0o755); err != nil {
		return err
	}
	return writeAtomic(dst, out)
}

func writeAtomic(dst string, b []byte) error {
	tmp := dst + ".tmp"
	if err := os.WriteFile(tmp, b, 0o644); err != nil {
		return err
	}
	if err := os.Rename(tmp, dst); err != nil {
		os.Remove(tmp)
		// fichier en lecture seule ou ouvert par le jeu : dernier essai directement
		os.Chmod(dst, 0o644)
		return os.WriteFile(dst, b, 0o644)
	}
	return nil
}

// mergeINI change les clés données et garde tout le reste (ordre, commentaires, encodage UTF-16).
func mergeINI(old []byte, text string, clear []string, flat bool) []byte {
	u16 := bytes.HasPrefix(old, []byte{0xff, 0xfe})
	src := string(old)
	if u16 {
		u := make([]uint16, (len(old)-2)/2)
		for i := range u {
			u[i] = binary.LittleEndian.Uint16(old[2+2*i:])
		}
		src = string(utf16.Decode(u))
	}
	type kv struct{ k, v string }
	if flat { // les vieux Minecraft lisent ce fichier sans accents
		var b strings.Builder
		for _, r := range text {
			if r < 128 {
				b.WriteRune(r)
			} else {
				for _, u := range utf16.Encode([]rune{r}) {
					fmt.Fprintf(&b, "\\u%04x", u)
				}
			}
		}
		text = b.String()
	}
	want, order, sec := map[string][]kv{}, []string{}, ""
	names := map[string]string{}
	for _, l := range strings.Split(text, "\n") {
		if strings.HasPrefix(l, "[") && !flat {
			names[strings.ToLower(l)] = l
			sec = strings.ToLower(l)
			order = append(order, sec)
		} else if k, v, ok := strings.Cut(l, "="); ok {
			want[sec] = append(want[sec], kv{k, v})
		}
	}
	if flat {
		order = []string{""}
	}
	eol := "\n"
	if strings.Contains(src, "\r\n") || (src == "" && runtime.GOOS == "windows") {
		eol = "\r\n"
	}
	lines := []string{}
	if s := strings.TrimRight(strings.ReplaceAll(src, "\r\n", "\n"), "\n"); s != "" {
		lines = strings.Split(s, "\n")
	}
	var out []string
	done := map[string]bool{}
	sec = ""
	flush := func() { // clés nouvelles, à la fin de la section
		at := len(out)
		for at > 0 && strings.TrimSpace(out[at-1]) == "" {
			at--
		}
		var add []string
		for _, x := range want[sec] {
			if id := sec + "\n" + strings.ToLower(x.k); !done[id] {
				done[id] = true
				add = append(add, x.k+"="+x.v)
			}
		}
		out = slices.Insert(out, at, add...)
	}
	for _, l := range lines {
		t := strings.TrimSpace(l)
		if !flat && strings.HasPrefix(t, "[") {
			flush()
			sec = strings.ToLower(t)
			out = append(out, l)
			continue
		}
		k, _, ok := strings.Cut(l, "=")
		k = strings.ToLower(strings.TrimSpace(k))
		if ok && want[sec] != nil && k != "" && !strings.ContainsAny(k[:1], ";#") {
			if slices.ContainsFunc(clear, func(c string) bool { return strings.HasPrefix(k, strings.ToLower(c)) }) {
				continue
			}
			hit := false
			for _, x := range want[sec] {
				if strings.ToLower(x.k) == k {
					hit = true
					if id := sec + "\n" + k; !done[id] {
						done[id] = true
						out = append(out, x.k+"="+x.v)
					}
				}
			}
			if hit {
				continue
			}
		}
		out = append(out, l)
	}
	flush()
	for _, s := range order {
		if s != "" && !slices.ContainsFunc(lines, func(l string) bool { return strings.ToLower(strings.TrimSpace(l)) == s }) {
			out = append(out, "", names[s])
			sec = s
			flush()
		}
	}
	res := strings.Join(out, eol) + eol
	if u16 {
		b := []byte{0xff, 0xfe}
		for _, c := range utf16.Encode([]rune(res)) {
			b = binary.LittleEndian.AppendUint16(b, c)
		}
		return b
	}
	return []byte(res)
}

var reComment = regexp.MustCompile(`(?s)<!--.*?-->`)

// xmlSet change le texte d'un élément : « a/b[2]/c ».
func xmlSet(doc, p, val string) (string, error) {
	masked := reComment.ReplaceAllStringFunc(doc, func(s string) string { return strings.Repeat(" ", len(s)) })
	from, to := 0, len(masked)
	for _, part := range strings.Split(p, "/") {
		name, n := part, 1
		if a, b, ok := strings.Cut(part, "["); ok {
			name = a
			n, _ = strconv.Atoi(strings.TrimSuffix(b, "]"))
		}
		pos := from
		for ; n > 0; n-- {
			o := strings.Index(masked[pos:to], "<"+name+">")
			if o < 0 {
				return "", fmt.Errorf("élément %s introuvable", p)
			}
			from = pos + o + len(name) + 2
			c := strings.Index(masked[from:to], "</"+name+">")
			if c < 0 {
				return "", fmt.Errorf("élément %s incorrect", p)
			}
			pos = from + c + 1
			if n == 1 {
				to = from + c
			}
		}
	}
	var b bytes.Buffer
	xml.EscapeText(&b, []byte(val))
	return doc[:from] + b.String() + doc[to:], nil
}
