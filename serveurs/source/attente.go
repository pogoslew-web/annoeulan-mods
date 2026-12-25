package main

import (
	"errors"
	"io"
	"os"
	"slices"
	"strings"
)

// Serveurs réglés avant que leur jeu soit sur ce PC : Install est vide jusqu'à ce que le jeu soit trouvé.

var errNoGame = errors.New("Le jeu n'est pas encore sur ce PC. Copie son dossier ou son zip sur un disque : il sera trouvé tout seul")

// anyInstall : un dossier de ce jeu où le programme du serveur est bien présent, ou "".
func (a *App) anyInstall(g *Game) string {
	for _, d := range a.installs(g.ID) {
		if g.findExe(d) != "" {
			return d
		}
	}
	return ""
}

// gameDir vérifie le dossier du jeu avant un démarrage. Jeu arrivé ou déplacé depuis : le serveur suit. nil : jeu absent.
func (a *App) gameDir(s *Server, g *Game) *Server {
	if g.findExe(s.Install) != "" {
		return s
	}
	d := a.anyInstall(g)
	if d == "" {
		return nil
	}
	a.setInstall([]string{s.ID}, d)
	return a.store.get(s.ID)
}

func (a *App) setInstall(ids []string, dir string) {
	a.store.edit(func(c *Config) error {
		for _, s := range c.Servers {
			if slices.Contains(ids, s.ID) {
				s.Install = dir
			}
		}
		return nil
	})
}

// linkGames relie les serveurs en attente aux jeux qui viennent d'être trouvés ou préparés.
func (a *App) linkGames() {
	wait := map[string][]string{}
	a.store.read(func(c *Config) {
		for _, s := range c.Servers {
			if s.Install == "" && len(c.Installs[s.Game]) > 0 {
				wait[s.Game] = append(wait[s.Game], s.ID)
			}
		}
	})
	for id, l := range wait {
		g := a.games[id]
		if g == nil {
			continue
		}
		if d := a.anyInstall(g); d != "" {
			a.setInstall(l, d)
			for _, s := range l {
				a.mon.event("ok", s, "jeu trouvé : le serveur est prêt à démarrer")
			}
		}
	}
}

// lastLine : la dernière ligne écrite par le serveur depuis son lancement, sans son mot de passe interne.
func lastLine(file string, from int64, secret string) string {
	f, err := os.Open(file)
	if err != nil {
		return ""
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil {
		return ""
	}
	if from > st.Size() {
		from = 0
	}
	f.Seek(max(from, st.Size()-4096), io.SeekStart)
	b, _ := io.ReadAll(io.LimitReader(f, 4096))
	t := reAnsi.ReplaceAllString(latin(b), "")
	if len(secret) > 8 {
		t = strings.ReplaceAll(t, secret, "••••••")
	}
	l := strings.FieldsFunc(t, func(r rune) bool { return r == '\n' || r == '\r' })
	for i := len(l) - 1; i >= 0; i-- {
		if x := strings.TrimSpace(l[i]); x != "" {
			if r := []rune(x); len(r) > 160 {
				x = string(r[:160]) + "…"
			}
			return x
		}
	}
	return ""
}
