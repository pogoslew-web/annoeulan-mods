package main

import (
	"encoding/base64"
	"encoding/json"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"
	"time"
)

func TestTrailer(t *testing.T) {
	j, _ := json.Marshal(Trailer{URL: "http://169.254.1.10/annoeulan-mods", Dev: strings.Repeat("ab", 16)})
	data := append([]byte("MZ...binaire..."), []byte(trailerStart+base64.StdEncoding.EncodeToString(j)+trailerEnd)...)
	tr, err := readTrailer(data)
	if err != nil || tr.URL != "http://169.254.1.10/annoeulan-mods/" || tr.Dev != strings.Repeat("ab", 16) {
		t.Fatalf("fiche mal lue : %+v %v", tr, err)
	}
	if _, err := readTrailer([]byte("MZ sans fiche")); err == nil {
		t.Fatal("fiche inventée")
	}
	bad, _ := json.Marshal(Trailer{URL: "javascript:alert(1)", Dev: "zz"})
	if _, err := readTrailer([]byte(trailerStart + base64.StdEncoding.EncodeToString(bad) + trailerEnd)); err == nil {
		t.Fatal("adresse invalide acceptée")
	}
}

func TestConfig(t *testing.T) {
	p := t.TempDir() + "/c.json"
	c := loadConfig(p)
	if c.Corner != CornerTopRight || c.Opacity != 88 || c.Channel != "general" {
		t.Fatalf("défauts : %+v", c)
	}
	os.WriteFile(p, []byte(`{"corner":"n'importe","opacity":5,"channel":"../x","dev":"12"}`), 0o600)
	c = loadConfig(p)
	if c.Corner != CornerTopRight || c.Opacity != 88 || c.Channel != "general" || c.Dev != "" {
		t.Fatalf("valeurs abîmées non corrigées : %+v", c)
	}
	c.Corner = CornerBottomLeft
	if err := saveConfig(p, c); err != nil {
		t.Fatal(err)
	}
	if loadConfig(p).Corner != CornerBottomLeft {
		t.Fatal("réglage non gardé")
	}
	if !applyTrailer(&c, Trailer{URL: "http://a/b/", Dev: strings.Repeat("c", 32)}) || c.URL != "http://a/b/" {
		t.Fatal("fiche non appliquée")
	}
}

func TestFoldMentionHue(t *testing.T) {
	if fold("Éloïse") != "eloise" {
		t.Fatal(fold("Éloïse"))
	}
	if !mentions("salut @eloise ça va", "Éloïse") || mentions("salut eloise", "Éloïse") || mentions("@x", "") {
		t.Fatal("mentions")
	}
	// même couleur que le site : hue('Alpha') calculé par js/core.js
	if hue("Alpha") != 38 || hue("Éloïse") != 251 || hue("Zoé🎮") != 2 {
		t.Fatalf("hue Alpha = %d", hue("Alpha"))
	}
}

func TestIngest(t *testing.T) {
	m := NewModel("general")
	m.Me.Name = "Bob"
	m.Channels = []Channel{{ID: "general", Name: "Général"}, {ID: "annonces", Name: "Annonces", Org: true}, {ID: "joueurs", Name: "Joueurs"}}
	now := time.Now()
	// premier chargement : pas de bulle pour l'existant
	if a := m.ingest("general", []Message{{ID: 1, Name: "A", Text: "vieux"}}, now, false); len(a) != 0 {
		t.Fatal("bulle pour un vieux message")
	}
	a := m.ingest("general", []Message{{ID: 1}, {ID: 2, Name: "A", Text: "salut @bob"}, {ID: 3, Name: "Bob", Text: "moi", Mine: true}, {ID: 4, Name: "C", Text: "yo"}}, now, false)
	if len(a) != 2 || a[0].Kind != KindMention || a[1].Kind != KindNormal || m.Unread != 2 {
		t.Fatalf("bulles : %+v unread=%d", a, m.Unread)
	}
	// autres salons : annonces en bulle, messages ordinaires seulement comptés
	m.Seen["annonces"], m.Seen["joueurs"] = 0, 0
	a = m.ingest("annonces", []Message{{ID: 5, Name: "Organisation", Text: "Pizza !", Org: true}}, now, false)
	if len(a) != 1 || a[0].Kind != KindOrg || a[0].Channel != "Annonces" {
		t.Fatalf("annonce : %+v", a)
	}
	if a = m.ingest("joueurs", []Message{{ID: 6, Name: "D", Text: "qui joue ?"}}, now, false); len(a) != 0 || m.Unread != 4 {
		t.Fatalf("autre salon : %+v unread=%d", a, m.Unread)
	}
	if a = m.ingest("general", []Message{{ID: 7, Name: "E", Text: "vu dans le panneau"}}, now, true); len(a) != 0 || m.Unread != 4 {
		t.Fatal("bulle créée alors que le panneau est ouvert")
	}
	if !m.prune(now.Add(10*time.Second)) || len(m.Toasts) != 2 {
		t.Fatalf("expiration : %d bulles", len(m.Toasts))
	}
	m.Channels[0].Last, m.Channels[2].Last = 4, 9
	if o := m.othersToCheck(); len(o) != 1 || o[0] != "joueurs" {
		t.Fatalf("salons à relire : %v", o)
	}
	if m.nextChannel() != "annonces" {
		t.Fatal("salon suivant")
	}
}

func TestDisplayText(t *testing.T) {
	s := displayText(Message{Text: "go", Inv: &Invite{Title: "Halo 2", Max: 8, Joined: []string{"a", "b"}}, Re: &Reply{Name: "Zed"}})
	if s != "↪ Zed : 🎮 Cherche joueurs : Halo 2 (2/8) — go" {
		t.Fatal(s)
	}
}

// Avec le site de test : AL_TEST_URL=http://127.0.0.1:8090/annoeulan-mods/ go test -run Site
func TestSite(t *testing.T) {
	base := os.Getenv("AL_TEST_URL")
	if base == "" {
		t.Skip("AL_TEST_URL non défini")
	}
	dev := strings.Repeat("7e", 16)
	c := NewClient(base, dev)
	c.Extra = map[string]string{"X-Test-Ip": "169.254.44.4"}
	name := "Ovl" + itoa(int(time.Now().Unix()%100000))
	if _, err := c.Claim(name, "code-ovl"); err != nil {
		t.Fatal("pseudo :", err)
	}
	p, err := c.Pseudo()
	if err != nil || p.Name != name || !p.Protected {
		t.Fatalf("pseudo relu : %+v %v", p, err)
	}
	s, err := c.State("general", 0, 0, false)
	if err != nil || !s.OK || len(s.Channels) == 0 {
		t.Fatalf("état : %v %+v", err, s)
	}
	m := NewModel("general")
	m.Me.Name = name
	m.applyState(s, time.Now(), false)
	if _, err := c.Send("general", "Bonjour depuis le chat superposé"); err != nil {
		t.Fatal("envoi :", err)
	}
	s2, err := c.State("general", s.Rev, s.Presence.Rev, false)
	if err != nil || s2.Same {
		t.Fatalf("nouvel état : %v same=%v", err, s2 != nil && s2.Same)
	}
	last := s2.Messages[len(s2.Messages)-1]
	if last.Name != name || !last.Mine {
		t.Fatalf("message : %+v", last)
	}
	s3, err := c.State("general", s2.Rev, s2.Presence.Rev, false)
	if err != nil || !s3.Same {
		t.Fatalf("rien de neuf attendu : %v", err)
	}
	if _, err := c.Send("annonces", "test"); err == nil {
		t.Fatal("écriture dans Annonces acceptée")
	} else {
		t.Log("annonces :", err)
	}
}

func TestDiscover(t *testing.T) {
	_, n, _ := net.ParseCIDR("192.168.1.0/24")
	if h := subnetHosts(n); len(h) != 254 || h[0] != "192.168.1.1" || h[253] != "192.168.1.254" {
		t.Fatalf("réseau /24 : %d %v", len(h), h[:2])
	}
	_, n, _ = net.ParseCIDR("169.254.0.0/16")
	n.IP = net.ParseIP("169.254.7.20").To4()
	if h := subnetHosts(n); len(h) != 508 || h[0] != "169.254.7.1" || h[254] != "169.254.1.1" {
		t.Fatalf("réseau 169.254 : %d", len(h))
	}
	paths, ports := sitePaths([]string{"http://192.168.1.5:8090/annoeulan-mods/"})
	if paths[0] != "/annoeulan-mods/" || ports[0] != "8090" || ports[len(ports)-1] != "80" {
		t.Fatal(paths, ports)
	}
	// un faux site sur ce PC : retrouvé par le parcours des PC (adresse connue hors service)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/annoeulan-mods/api/pseudo.php" {
			w.Write([]byte(`{"ok":true,"api":"annoeulan-pseudo","name":""}`))
			return
		}
		http.NotFound(w, r)
	}))
	defer srv.Close()
	_, port, _ := net.SplitHostPort(srv.Listener.Addr().String())
	check := func(u string) bool { _, err := NewClient(u, "").Pseudo(); return err == nil }
	got := discover([]string{"http://127.0.0.1:1/annoeulan-mods/", "http://127.0.0.1:" + port + "/x/"}, []string{"127.0.0.2", "127.0.0.1"}, check)
	if got != "http://127.0.0.1:"+port+"/annoeulan-mods/" {
		t.Fatal("site non retrouvé :", got)
	}
	if discover(nil, []string{"127.0.0.1"}, func(string) bool { return false }) != "" {
		t.Fatal("faux positif")
	}
}
