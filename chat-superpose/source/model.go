package main

// Ce que le chat superposé affiche : messages qui apparaissent puis s'effacent (« bulles »), historique
// du salon suivi, mentions et annonces. Partagé entre la boucle réseau et l'affichage (verrou).

import (
	"strings"
	"sync"
	"time"
	"unicode"
)

const (
	KindNormal = iota
	KindMention
	KindOrg
)

type Toast struct {
	Msg     Message
	Channel string // nom du salon, si ce n'est pas le salon suivi
	Kind    int
	Born    time.Time
	Until   time.Time
}

var accents = map[rune]rune{
	'à': 'a', 'á': 'a', 'â': 'a', 'ã': 'a', 'ä': 'a', 'å': 'a', 'ç': 'c', 'è': 'e', 'é': 'e', 'ê': 'e', 'ë': 'e',
	'ì': 'i', 'í': 'i', 'î': 'i', 'ï': 'i', 'ñ': 'n', 'ò': 'o', 'ó': 'o', 'ô': 'o', 'õ': 'o', 'ö': 'o',
	'ù': 'u', 'ú': 'u', 'û': 'u', 'ü': 'u', 'ý': 'y', 'ÿ': 'y',
}

// fold : minuscules sans accents, comme le site (« Éloïse » = « eloise »).
func fold(s string) string {
	var b strings.Builder
	for _, r := range strings.ToLower(s) {
		if a, ok := accents[r]; ok {
			r = a
		}
		if unicode.Is(unicode.Mn, r) {
			continue
		}
		b.WriteRune(r)
	}
	return b.String()
}

// mentions : le message contient « @MonPseudo » (sans tenir compte des majuscules ni des accents).
func mentions(text, me string) bool {
	n := fold(me)
	return n != "" && strings.Contains(fold(text), "@"+n)
}

// hue : couleur du pseudo, la même que sur le site (avatar du chat).
func hue(name string) int {
	h := 0
	for _, u := range utf16Units(fold(name)) {
		h = (h*31 + int(u)) % 360
	}
	return h
}

func utf16Units(s string) []uint16 {
	var out []uint16
	for _, r := range s {
		if r >= 0x10000 {
			r -= 0x10000
			out = append(out, uint16(0xD800+(r>>10)), uint16(0xDC00+(r&0x3FF)))
		} else {
			out = append(out, uint16(r))
		}
	}
	return out
}

// Durées d'affichage des bulles.
var (
	lifeNormal  = 9 * time.Second
	lifeMention = 25 * time.Second
	lifeOrg     = 30 * time.Second
)

const maxHistory = 150

type Model struct {
	mu       sync.Mutex
	Channel  string         // salon suivi
	Channels []Channel      // salons du site
	History  []Message      // messages du salon suivi
	Toasts   []Toast        // bulles en cours
	Seen     map[string]int // dernier message vu par salon
	Me       Me             // pseudo de l'appareil
	Online   []string       // joueurs sur le chat
	Typing   []string       // en train d'écrire dans le salon suivi
	Status   string         // problème en cours (serveur injoignable…), vide si tout va bien
	Unread   int            // messages arrivés pendant que le chat est replié
	Rev      int            // révision du chat connue
	Prev     int            // révision de la présence connue
	On       bool           // chat ouvert par l'organisation
	Ready    bool           // premier chargement fait
	Version  int            // change à chaque modification (pour redessiner)
}

func NewModel(channel string) *Model {
	return &Model{Channel: channel, Seen: map[string]int{}, On: true}
}

func (m *Model) touch() { m.Version++ }

// ingest ajoute les nouveaux messages d'un salon ; renvoie les bulles créées (et s'il faut sonner).
// Au premier chargement d'un salon, rien n'apparaît : seuls les messages arrivés ensuite font une bulle.
func (m *Model) ingest(ch string, msgs []Message, now time.Time, active bool) (added []Toast) {
	first := false
	seen, ok := m.Seen[ch]
	if !ok {
		first = true
	}
	max := seen
	for _, msg := range msgs {
		if msg.ID > max {
			max = msg.ID
		}
		// panneau ouvert (active) : le joueur voit déjà les messages, ni bulle ni « non lu »
		if first || active || msg.ID <= seen || msg.Mine || msg.Sys {
			continue
		}
		t := Toast{Msg: msg, Kind: KindNormal, Born: now}
		switch {
		case msg.Org:
			t.Kind = KindOrg
		case mentions(msg.Text, m.Me.Name):
			t.Kind = KindMention
		}
		if ch != m.Channel {
			// autre salon : seulement les annonces et les mentions font une bulle ; le reste compte en non lu
			if t.Kind == KindNormal {
				if !active {
					m.Unread++
				}
				continue
			}
			t.Channel = m.channelName(ch)
		}
		switch t.Kind {
		case KindOrg:
			t.Until = now.Add(lifeOrg)
		case KindMention:
			t.Until = now.Add(lifeMention)
		default:
			t.Until = now.Add(lifeNormal)
		}
		if !active {
			m.Unread++
		}
		added = append(added, t)
	}
	m.Seen[ch] = max
	if len(added) > 0 {
		m.Toasts = append(m.Toasts, added...)
		if len(m.Toasts) > 12 {
			m.Toasts = m.Toasts[len(m.Toasts)-12:]
		}
		m.touch()
	}
	return added
}

func (m *Model) channelName(id string) string {
	for _, c := range m.Channels {
		if c.ID == id {
			return c.Name
		}
	}
	return id
}

// prune retire les bulles expirées ; vrai si la liste a changé.
func (m *Model) prune(now time.Time) bool {
	k := 0
	for _, t := range m.Toasts {
		if now.Before(t.Until) {
			m.Toasts[k] = t
			k++
		}
	}
	if k == len(m.Toasts) {
		return false
	}
	m.Toasts = m.Toasts[:k]
	m.touch()
	return true
}

// applyState intègre la réponse du site pour le salon suivi.
func (m *Model) applyState(s *ChatState, now time.Time, active bool) []Toast {
	if s.Presence != nil {
		m.Online = s.Presence.Online
		m.Typing = m.Typing[:0]
		for _, t := range s.Presence.Typing {
			if t.C == m.Channel && fold(t.N) != fold(m.Me.Name) {
				m.Typing = append(m.Typing, t.N)
			}
		}
		m.Prev = s.Presence.Rev
		m.touch()
	}
	if s.Same {
		return nil
	}
	m.Rev = s.Rev
	m.On = s.On
	if len(s.Channels) > 0 {
		m.Channels = s.Channels
	}
	if s.Me != nil {
		m.Me.Name, m.Me.Muted, m.Me.Banned, m.Me.Reason = s.Me.Name, s.Me.Muted, s.Me.Banned, s.Me.Reason
	}
	var added []Toast
	if s.Ch == m.Channel {
		h := s.Messages
		if len(h) > maxHistory {
			h = h[len(h)-maxHistory:]
		}
		m.History = h
		added = m.ingest(s.Ch, s.Messages, now, active)
	}
	m.Ready = true
	m.touch()
	return added
}

// othersToCheck : salons (autres que le suivi) qui ont reçu des messages depuis la dernière lecture.
func (m *Model) othersToCheck() []string {
	var out []string
	for _, c := range m.Channels {
		if c.ID == m.Channel {
			continue
		}
		if seen, ok := m.Seen[c.ID]; !ok {
			m.Seen[c.ID] = c.Last // premier passage : l'existant ne compte pas
		} else if c.Last > seen {
			out = append(out, c.ID)
		}
	}
	return out
}

// setChannel change de salon suivi : tout sera relu.
func (m *Model) setChannel(id string) {
	if id == m.Channel {
		return
	}
	m.Channel = id
	m.History = nil
	m.Rev = 0
	m.Typing = nil
	m.touch()
}

// nextChannel : salon suivant (touche Tab).
func (m *Model) nextChannel() string {
	if len(m.Channels) == 0 {
		return m.Channel
	}
	for i, c := range m.Channels {
		if c.ID == m.Channel {
			return m.Channels[(i+1)%len(m.Channels)].ID
		}
	}
	return m.Channels[0].ID
}

// lastMessages : les derniers messages du salon suivi (mode « toujours affichés »).
func (m *Model) lastMessages(n int) []Toast {
	var out []Toast
	h := m.History
	for i := len(h) - 1; i >= 0 && len(out) < n; i-- {
		if h[i].Sys {
			continue
		}
		k := KindNormal
		if h[i].Org {
			k = KindOrg
		} else if !h[i].Mine && mentions(h[i].Text, m.Me.Name) {
			k = KindMention
		}
		out = append([]Toast{{Msg: h[i], Kind: k}}, out...)
	}
	return out
}

// displayText : texte d'un message tel qu'affiché (invitation « Qui joue ? », réponse).
func displayText(msg Message) string {
	t := strings.TrimSpace(msg.Text)
	if msg.Inv != nil {
		inv := "🎮 Cherche joueurs : " + msg.Inv.Title
		if msg.Inv.Max > 0 {
			inv += " (" + itoa(len(msg.Inv.Joined)) + "/" + itoa(msg.Inv.Max) + ")"
		}
		if t != "" {
			t = inv + " — " + t
		} else {
			t = inv
		}
	}
	if msg.Re != nil && msg.Re.Name != "" {
		t = "↪ " + msg.Re.Name + " : " + t
	}
	r := []rune(t)
	if len(r) > 400 {
		t = string(r[:400]) + "…"
	}
	return t
}

func itoa(n int) string {
	if n == 0 {
		return "0"
	}
	neg := n < 0
	if neg {
		n = -n
	}
	var b [20]byte
	i := len(b)
	for n > 0 {
		i--
		b[i] = byte('0' + n%10)
		n /= 10
	}
	if neg {
		i--
		b[i] = '-'
	}
	return string(b[i:])
}
