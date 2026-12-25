package main

// Réglages du chat superposé, gardés d'une LAN à l'autre dans %APPDATA%\AnnoeuLAN\chat-superpose.json.
// L'adresse du site et l'identifiant de l'appareil arrivent au premier lancement par la « fiche » que le site
// colle à la fin du programme quand on le télécharge (api/superposer.php) : même pseudo que dans le navigateur.

import (
	"bytes"
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"strings"
)

const (
	trailerStart = "\n#ANNOEULAN-CHAT#"
	trailerEnd   = "#FIN#"
)

// Corners : position du chat à l'écran.
const (
	CornerTopLeft     = "haut-gauche"
	CornerTopRight    = "haut-droit"
	CornerBottomLeft  = "bas-gauche"
	CornerBottomRight = "bas-droit"
)

type Config struct {
	URL      string   `json:"url"`           // http://192.168.1.10/annoeulan-mods/
	Alt      []string `json:"alt,omitempty"` // autres adresses du même site (nom du PC serveur…) si le DHCP change son adresse
	Dev      string   `json:"dev"`           // identifiant de l'appareil (32 caractères hexadécimaux), comme le navigateur
	Corner   string   `json:"corner"`        // haut-gauche, haut-droit, bas-gauche, bas-droit
	Screen   int      `json:"screen"`        // 0 : écran principal, 1 : deuxième écran…
	Size     int      `json:"size"`          // 0 petit, 1 moyen, 2 grand
	Opacity  int      `json:"opacity"`       // en %, 50 à 100
	Always   bool     `json:"always"`        // derniers messages toujours affichés (sinon : ils s'effacent)
	Sound    bool     `json:"sound"`         // son pour les mentions et les annonces
	SoundAll bool     `json:"soundAll"`      // son à chaque message
	Channel  string   `json:"channel"`       // salon suivi
}

var hexDev = regexp.MustCompile(`^[a-f0-9]{32}$`)

func defaultConfig() Config {
	return Config{Corner: CornerTopRight, Size: 1, Opacity: 88, Sound: true, Channel: "general"}
}

// normalize corrige les valeurs absentes ou abîmées (fichier modifié à la main…).
func (c *Config) normalize() {
	d := defaultConfig()
	switch c.Corner {
	case CornerTopLeft, CornerTopRight, CornerBottomLeft, CornerBottomRight:
	default:
		c.Corner = d.Corner
	}
	if c.Size < 0 || c.Size > 2 {
		c.Size = d.Size
	}
	if c.Opacity < 50 || c.Opacity > 100 {
		c.Opacity = d.Opacity
	}
	if c.Screen < 0 || c.Screen > 8 {
		c.Screen = 0
	}
	if c.Channel == "" || !regexp.MustCompile(`^[a-z0-9_-]{1,40}$`).MatchString(c.Channel) {
		c.Channel = d.Channel
	}
	if !hexDev.MatchString(c.Dev) {
		c.Dev = ""
	}
	c.URL = cleanURL(c.URL)
}

// cleanURL garde une adresse http(s) de site, terminée par « / », ou rien.
func cleanURL(u string) string {
	u = strings.TrimSpace(u)
	if !strings.HasPrefix(u, "http://") && !strings.HasPrefix(u, "https://") {
		return ""
	}
	if strings.ContainsAny(u, " \"'<>\\") {
		return ""
	}
	if i := strings.IndexAny(u, "?#"); i >= 0 {
		u = u[:i]
	}
	if !strings.HasSuffix(u, "/") {
		u += "/"
	}
	return u
}

// Trailer : fiche ajoutée par le site à la fin du programme téléchargé.
type Trailer struct {
	URL string   `json:"url"`
	Dev string   `json:"dev"`
	Alt []string `json:"alt,omitempty"` // adresses de secours : nom du PC serveur, ses autres adresses
}

// readTrailer lit la fiche à la fin des données (les 8 derniers Ko suffisent).
func readTrailer(tail []byte) (Trailer, error) {
	var t Trailer
	i := bytes.LastIndex(tail, []byte(trailerStart))
	if i < 0 {
		return t, errors.New("pas de fiche")
	}
	rest := tail[i+len(trailerStart):]
	j := bytes.Index(rest, []byte(trailerEnd))
	if j < 0 {
		return t, errors.New("fiche incomplète")
	}
	raw, err := base64.StdEncoding.DecodeString(string(rest[:j]))
	if err != nil {
		return t, err
	}
	if err := json.Unmarshal(raw, &t); err != nil {
		return t, err
	}
	t.URL = cleanURL(t.URL)
	if !hexDev.MatchString(t.Dev) {
		t.Dev = ""
	}
	if t.URL == "" {
		return t, errors.New("fiche sans adresse")
	}
	return t, nil
}

func readOwnTrailer() (Trailer, error) {
	exe, err := os.Executable()
	if err != nil {
		return Trailer{}, err
	}
	f, err := os.Open(exe)
	if err != nil {
		return Trailer{}, err
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil {
		return Trailer{}, err
	}
	n := int64(8192)
	if st.Size() < n {
		n = st.Size()
	}
	buf := make([]byte, n)
	if _, err := f.ReadAt(buf, st.Size()-n); err != nil {
		return Trailer{}, err
	}
	return readTrailer(buf)
}

func configPath() string {
	dir, err := os.UserConfigDir()
	if err != nil || dir == "" {
		dir = "."
	}
	return filepath.Join(dir, "AnnoeuLAN", "chat-superpose.json")
}

func loadConfig(path string) Config {
	c := defaultConfig()
	if b, err := os.ReadFile(path); err == nil {
		_ = json.Unmarshal(b, &c)
	}
	c.normalize()
	return c
}

func saveConfig(path string, c Config) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	b, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// applyTrailer : la fiche du téléchargement l'emporte sur l'adresse et l'appareil enregistrés
// (nouveau téléchargement = nouvelle adresse de serveur ou autre navigateur).
func applyTrailer(c *Config, t Trailer) bool {
	changed := false
	if t.URL != "" && t.URL != c.URL {
		c.URL = t.URL
		changed = true
	}
	if t.Dev != "" && t.Dev != c.Dev {
		c.Dev = t.Dev
		changed = true
	}
	if len(t.Alt) > 0 {
		var alt []string
		for _, u := range t.Alt {
			if u = cleanURL(u); u != "" && u != c.URL && len(alt) < 8 {
				alt = append(alt, u)
			}
		}
		c.Alt = alt
		changed = true
	}
	return changed
}
