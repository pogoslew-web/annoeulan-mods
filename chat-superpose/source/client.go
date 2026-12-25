package main

// Échanges avec le site de la LAN : mêmes API que le chat du navigateur (api/chat.php, api/pseudo.php),
// avec le même identifiant d'appareil (en-tête X-AL-Device). Aucun autre serveur n'est contacté.

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"sync/atomic"
	"time"
)

type Channel struct {
	ID   string `json:"id"`
	Name string `json:"name"`
	Org  bool   `json:"org"`
	Last int    `json:"last"`
}

type Reply struct {
	ID   int    `json:"id"`
	Name string `json:"name"`
	T    string `json:"t"`
}

type Invite struct {
	Title  string   `json:"title"`
	Max    int      `json:"max"`
	Joined []string `json:"joined"`
}

type Message struct {
	ID   int     `json:"id"`
	Ch   string  `json:"ch"`
	Name string  `json:"name"`
	Text string  `json:"text"`
	At   int64   `json:"at"`
	Org  bool    `json:"org"`
	Sys  bool    `json:"sys"`
	Mine bool    `json:"mine"`
	Re   *Reply  `json:"re"`
	Inv  *Invite `json:"inv"`
}

type Typing struct {
	N string `json:"n"`
	C string `json:"c"`
}

type Presence struct {
	Rev    int      `json:"rev"`
	Online []string `json:"online"`
	Typing []Typing `json:"typing"`
}

type Me struct {
	Name      string `json:"name"`
	Protected bool   `json:"protected"`
	Muted     int64  `json:"muted"`
	Banned    int64  `json:"banned"`
	Reason    string `json:"reason"`
}

type ChatState struct {
	OK       bool      `json:"ok"`
	API      string    `json:"api"`
	Error    string    `json:"error"`
	Same     bool      `json:"same"`
	Rev      int       `json:"rev"`
	Ch       string    `json:"ch"`
	On       bool      `json:"on"`
	Channels []Channel `json:"channels"`
	Pinned   *Message  `json:"pinned"`
	Messages []Message `json:"messages"`
	Me       *Me       `json:"me"`
	Presence *Presence `json:"presence"`
	Max      int       `json:"max"`
}

type PseudoState struct {
	Me
	OK     bool   `json:"ok"`
	API    string `json:"api"`
	Error  string `json:"error"`
	Notice string `json:"notice"`
}

// ErrServer : le site a répondu mais refuse (message à afficher tel quel).
type ErrServer struct{ Msg string }

func (e ErrServer) Error() string { return e.Msg }

type Client struct {
	base  atomic.Value // string : http://192.168.1.10/annoeulan-mods/ (peut changer : serveur retrouvé ailleurs)
	Dev   string
	Extra map[string]string // tests uniquement
	HTTP  *http.Client
}

// Base : adresse du site (lue et changée depuis plusieurs fils).
func (c *Client) Base() string { v, _ := c.base.Load().(string); return v }

// SetBase change l'adresse du site (serveur retrouvé à une autre adresse).
func (c *Client) SetBase(u string) { c.base.Store(cleanURL(u)) }

func NewClient(base, dev string) *Client {
	c := &Client{Dev: dev, HTTP: &http.Client{Timeout: 6 * time.Second}}
	c.SetBase(base)
	return c
}

const userAgent = "AnnoeuLAN-chat-superpose/1"

func (c *Client) do(method, file string, q url.Values, form url.Values, out any) error {
	b := c.Base()
	if b == "" {
		return errors.New("adresse du site inconnue")
	}
	u := b + "api/" + file
	if len(q) > 0 {
		u += "?" + q.Encode()
	}
	var body io.Reader
	if form != nil {
		body = strings.NewReader(form.Encode())
	}
	req, err := http.NewRequest(method, u, body)
	if err != nil {
		return err
	}
	if form != nil {
		req.Header.Set("Content-Type", "application/x-www-form-urlencoded")
	}
	req.Header.Set("User-Agent", userAgent)
	req.Header.Set("Cache-Control", "no-store")
	if c.Dev != "" {
		req.Header.Set("X-AL-Device", c.Dev)
	}
	for k, v := range c.Extra {
		req.Header.Set(k, v)
	}
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if err != nil {
		return err
	}
	if err := json.Unmarshal(raw, out); err != nil {
		return fmt.Errorf("réponse inattendue du site (HTTP %d)", resp.StatusCode)
	}
	return nil
}

// State lit un salon. rev / prev : dernières révisions connues (0 = tout renvoyer).
func (c *Client) State(ch string, rev, prev int, typing bool) (*ChatState, error) {
	q := url.Values{"ch": {ch}}
	if rev > 0 {
		q.Set("rev", strconv.Itoa(rev))
		q.Set("prev", strconv.Itoa(prev))
	}
	if typing {
		q.Set("typing", "1")
	}
	var s ChatState
	if err := c.do("GET", "chat.php", q, nil, &s); err != nil {
		return nil, err
	}
	if s.API != "annoeulan-chat" {
		if s.Error != "" {
			return nil, ErrServer{s.Error}
		}
		return nil, errors.New("ce n'est pas le chat d'un site Annoeu'LAN")
	}
	return &s, nil
}

// Send publie un message ; renvoie l'état du salon (ou l'erreur du site : sourdine, mode lent…).
func (c *Client) Send(ch, text string) (*ChatState, error) {
	var s ChatState
	if err := c.do("POST", "chat.php", nil, url.Values{"action": {"send"}, "ch": {ch}, "text": {text}}, &s); err != nil {
		return nil, err
	}
	if !s.OK {
		if s.Error == "" {
			s.Error = "Message refusé par le site."
		}
		return &s, ErrServer{s.Error}
	}
	return &s, nil
}

func (c *Client) Pseudo() (*PseudoState, error) {
	var p PseudoState
	if err := c.do("GET", "pseudo.php", nil, nil, &p); err != nil {
		return nil, err
	}
	if p.API != "annoeulan-pseudo" {
		if p.Error != "" {
			return nil, ErrServer{p.Error}
		}
		return nil, errors.New("ce n'est pas un site Annoeu'LAN")
	}
	return &p, nil
}

// Claim : récupérer (ou créer) son pseudo protégé avec son code secret.
func (c *Client) Claim(name, code string) (*PseudoState, error) {
	var p PseudoState
	if err := c.do("POST", "pseudo.php", nil, url.Values{"action": {"claim"}, "name": {name}, "code": {code}, "recover": {"1"}}, &p); err != nil {
		return nil, err
	}
	if !p.OK {
		if p.Error == "" {
			p.Error = "Pseudo refusé."
		}
		return &p, ErrServer{p.Error}
	}
	return &p, nil
}
