package main

import (
	"crypto/pbkdf2"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"sync"
	"time"
)

var errWindows = errors.New("disponible seulement sous Windows")

type Server struct {
	ID          string         `json:"id"`
	Game        string         `json:"game"`
	Install     string         `json:"install"`
	Settings    map[string]any `json:"settings"`
	Ports       map[string]int `json:"ports"`
	Secret      string         `json:"secret"`
	AutoStart   bool           `json:"autoStart"`
	AutoRestart bool           `json:"autoRestart"`
	Public      bool           `json:"public"`
	Args        string         `json:"args,omitempty"` // options en plus, saisies sur le PC serveur
	Window      bool           `json:"window,omitempty"`
	Tag         string         `json:"tag,omitempty"` // serveur d'un match de tournoi : « tournoi-<id>-<tour>-<match> »
}

// Template : un modèle de serveur, pour créer un serveur en un clic (et ceux des matchs de tournoi).
type Template struct {
	ID          string         `json:"id"`
	Name        string         `json:"name"`
	Game        string         `json:"game"`
	Settings    map[string]any `json:"settings"`
	Public      bool           `json:"public"`
	AutoRestart bool           `json:"autoRestart"`
	Window      bool           `json:"window,omitempty"`
}
type Hosted struct {
	ID       string `json:"id"`
	Game     string `json:"game"`
	Host     string `json:"host"` // qui héberge
	Name     string `json:"name"`
	Addr     string `json:"addr"`
	Port     int    `json:"port"`
	Note     string `json:"note"`
	Password bool   `json:"password"`
	Since    int64  `json:"since"`
}
type Config struct {
	Title     string              `json:"title"`
	Message   string              `json:"message"`
	Port      int                 `json:"port"`
	IP        string              `json:"ip"`  // adresse affichée ; vide : choix automatique
	Net       string              `json:"net"` // connexion ouverte aux joueurs : "" les deux, "cable" ou "wifi"
	Java      string              `json:"java"`
	Salt      string              `json:"salt"`
	Hash      string              `json:"hash"`
	Sessions  map[string]int64    `json:"sessions"` // empreinte → fin de validité
	Installs  map[string][]string `json:"installs"`
	Zips      []string            `json:"zips"` // zips de jeux trouvés sur les disques
	Servers   []*Server           `json:"servers"`
	Hosted    []*Hosted           `json:"hosted"`
	Firewall  []string            `json:"firewall"`
	FwAsked   string              `json:"fwAsked"` // programme pour lequel Windows a déjà demandé l'autorisation
	WWW       string              `json:"www"`     // dossier www de WAMP, quand le panneau LAN y est installé
	Share     string              `json:"share"`   // dossier des téléchargements ; vide : à côté des réglages
	TWWeb     bool                `json:"twWeb"`   // le serveur Teeworlds web a déjà été créé une fois
	Templates []*Template         `json:"templates"`
	Alerts    struct {
		CPU  int `json:"cpu"`
		RAM  int `json:"ram"`
		Disk int `json:"disk"` // Go libres
	} `json:"alerts"`
}

type Store struct {
	mu  sync.Mutex
	dir string
	c   Config
}

func openStore(dir string) (*Store, error) {
	s := &Store{dir: dir}
	s.c = Config{Title: title, Port: 8090, Sessions: map[string]int64{}, Installs: map[string][]string{}}
	s.c.Alerts.CPU, s.c.Alerts.RAM, s.c.Alerts.Disk = 90, 90, 5
	if solo() {
		s.c.Port = 8091 // les deux programmes peuvent être ouverts ensemble
	}
	b, err := os.ReadFile(filepath.Join(dir, "config.json"))
	if errors.Is(err, os.ErrNotExist) {
		return s, nil
	}
	if err == nil {
		err = json.Unmarshal(b, &s.c)
	}
	if err != nil {
		// Fichier abîmé (coupure de courant) : la copie de secours prend le relais
		if b, e := os.ReadFile(filepath.Join(dir, "config.secours.json")); e == nil && json.Unmarshal(b, &s.c) == nil {
			err = nil
		}
	}
	if s.c.Sessions == nil {
		s.c.Sessions = map[string]int64{}
	}
	if s.c.Installs == nil {
		s.c.Installs = map[string][]string{}
	}
	for _, x := range s.c.Servers {
		if x.Settings == nil {
			x.Settings = map[string]any{}
		}
		if x.Ports == nil {
			x.Ports = map[string]int{}
		}
	}
	return s, err
}

// edit change la configuration puis l'enregistre ; une erreur annule tout.
func (s *Store) edit(f func(*Config) error) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	before, err := json.MarshalIndent(&s.c, "", " ")
	if err != nil {
		return err
	}
	if err = f(&s.c); err == nil {
		var b []byte
		if b, err = json.MarshalIndent(&s.c, "", " "); err == nil {
			writeAtomic(filepath.Join(s.dir, "config.secours.json"), before)
			if err = writeAtomic(filepath.Join(s.dir, "config.json"), b); err == nil {
				return nil
			}
		}
	}
	s.c = Config{}
	json.Unmarshal(before, &s.c)
	return err
}

func (s *Store) read(f func(*Config)) { s.mu.Lock(); defer s.mu.Unlock(); f(&s.c) }

func (c *Config) server(id string) *Server {
	for _, x := range c.Servers {
		if x.ID == id {
			return x
		}
	}
	return nil
}

// get donne une copie, utilisable sans verrou.
func (s *Store) get(id string) *Server {
	s.mu.Lock()
	defer s.mu.Unlock()
	x := s.c.server(id)
	if x == nil {
		return nil
	}
	b, _ := json.Marshal(x)
	y := &Server{}
	json.Unmarshal(b, y)
	return y
}

func randomHex(n int) string { b := make([]byte, n); rand.Read(b); return hex.EncodeToString(b) }

func hashCode(code, salt string) string {
	k, err := pbkdf2.Key(sha256.New, code, []byte(salt), 300000, 32)
	if err != nil {
		panic(err)
	}
	return hex.EncodeToString(k)
}
func (s *Store) setCode(code string) error {
	salt := randomHex(16)
	h := hashCode(code, salt)
	return s.edit(func(c *Config) error { c.Salt, c.Hash, c.Sessions = salt, h, map[string]int64{}; return nil })
}
func (s *Store) checkCode(code string) bool {
	var salt, hash string
	s.read(func(c *Config) { salt, hash = c.Salt, c.Hash })
	return hash != "" && subtle.ConstantTimeCompare([]byte(hashCode(code, salt)), []byte(hash)) == 1
}
func tokenKey(t string) string { h := sha256.Sum256([]byte(t)); return hex.EncodeToString(h[:]) }
func (s *Store) newSession(d time.Duration) (string, error) {
	t := randomHex(32)
	return t, s.edit(func(c *Config) error {
		now := time.Now().Unix()
		for k, end := range c.Sessions {
			if end < now {
				delete(c.Sessions, k)
			}
		}
		c.Sessions[tokenKey(t)] = now + int64(d.Seconds())
		return nil
	})
}
func (s *Store) validSession(t string) bool {
	ok := false
	s.read(func(c *Config) { ok = t != "" && c.Sessions[tokenKey(t)] > time.Now().Unix() })
	return ok
}
