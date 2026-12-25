package main

import (
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/netip"
	"os"
	"path/filepath"
	"slices"
	"sort"
	"strings"
	"sync"
	"time"
)

// Les connexions de ce PC : le câble du switch et le Wi-Fi de la box. Les deux marchent en même temps, et chaque
// joueur reçoit l'adresse de la connexion par laquelle il arrive. L'organisateur peut n'en garder qu'une.
const (
	kindCable = "cable"
	kindWifi  = "wifi"
	kindOther = "autre" // carte virtuelle, VPN… : jamais proposée ni coupée
)

// netLink : une adresse IPv4 de ce PC sur une connexion.
type netLink struct {
	IP    string `json:"ip"`
	Kind  string `json:"kind"`
	Name  string `json:"name"`
	Open  bool   `json:"open"` // ouverte aux joueurs
	mask  net.IPMask
	gw    string
	order int
}

type nic struct {
	kind, gw string
}

var (
	linksMu  sync.Mutex
	linksAt  time.Time
	linksNow []netLink
	addrKind map[string]string // toutes les adresses de ce PC, IPv6 comprises
	readNets = systemNets      // remplacé dans les tests
)

type rawAddr struct {
	name string
	nic  nic
	ip   *net.IPNet
}

// systemNets lit les cartes réseau branchées.
func systemNets() []rawAddr {
	var out []rawAddr
	ifs, _ := net.Interfaces()
	info := nicInfo()
	for _, i := range ifs {
		if i.Flags&net.FlagUp == 0 || i.Flags&net.FlagLoopback != 0 {
			continue
		}
		n := info[i.Name]
		name := strings.ToLower(i.Name)
		if n.kind == "" {
			n.kind = kindCable
		}
		if n.kind == kindCable && wifiNIC(name) { // des pilotes Wi-Fi se présentent comme une carte à câble
			n.kind = kindWifi
		}
		if virtualNIC(name) {
			n.kind = kindOther
		}
		as, _ := i.Addrs()
		for _, x := range as {
			if ip, ok := x.(*net.IPNet); ok {
				out = append(out, rawAddr{i.Name, n, ip})
			}
		}
	}
	return out
}

func wifiNIC(s string) bool {
	s = strings.ToLower(s)
	return strings.HasPrefix(s, "wl") || slices.ContainsFunc([]string{"wi-fi", "wifi", "wlan", "wireless", "sans fil", "802.11"}, func(v string) bool { return strings.Contains(s, v) })
}

func virtualNIC(s string) bool {
	s = strings.ToLower(s)
	return slices.ContainsFunc([]string{"virtual", "vethernet", "vmware", "hyper-v", "docker", "wsl", "hamachi", "tailscale", "zerotier", "wireguard", "tap-", "loopback", "bluetooth", "vpn", "br-", "veth"}, func(v string) bool { return strings.Contains(s, v) })
}

// links : les connexions de ce PC, la plus probable pour les joueurs d'abord. Relu toutes les 2 secondes au plus,
// donc un câble branché ou un Wi-Fi activé est vu tout de suite.
func links() []netLink {
	linksMu.Lock()
	defer linksMu.Unlock()
	if !linksAt.IsZero() && time.Since(linksAt) < 2*time.Second {
		return slices.Clone(linksNow)
	}
	var l []netLink
	kinds := map[string]string{}
	for _, r := range readNets() {
		kinds[r.ip.IP.String()] = r.nic.kind
		ip := r.ip.IP.To4()
		if ip == nil {
			continue
		}
		if !ip.IsPrivate() && !ip.IsLinkLocalUnicast() {
			r.nic.kind = kindOther // adresse d'internet : jamais donnée aux joueurs
		}
		o := 1 // le câble d'abord, avec l'adresse donnée par le DHCP (ou une adresse fixe du même réseau)
		switch {
		case r.nic.kind == kindOther:
			o = 9
		case ip.IsLinkLocalUnicast() && ip.String() == "169.254.1.10":
			o = 4 // LAN sans DHCP : adresse fixe conseillée autrefois
		case ip.IsLinkLocalUnicast():
			o = 5 // 169.254.x.x : pas d'adresse reçue du DHCP
		case r.nic.kind == kindWifi:
			o = 3
		}
		l = append(l, netLink{IP: ip.String(), Kind: r.nic.kind, Name: r.name, Open: true, mask: r.ip.Mask, gw: r.nic.gw, order: o})
	}
	sort.SliceStable(l, func(i, j int) bool { return l[i].order < l[j].order })
	linksNow, linksAt, addrKind = l, time.Now(), kinds
	return slices.Clone(l)
}

func localIPs() []string {
	out := []string{}
	for _, x := range links() {
		out = append(out, x.IP)
	}
	return out
}

// nets : les connexions, avec le choix de l'organisateur.
func (a *App) nets() []netLink {
	l, only := links(), a.netOnly()
	for i := range l {
		l[i].Open = only == "" || l[i].Kind == only || l[i].Kind == kindOther
	}
	return l
}

func (a *App) netOnly() string {
	v := ""
	a.store.read(func(c *Config) { v = c.Net })
	return v
}

// lanIP : l'adresse à donner aux joueurs quand rien ne dit par où ils arrivent.
func (a *App) lanIP() string {
	want := ""
	a.store.read(func(c *Config) { want = c.IP })
	first := ""
	for _, x := range a.nets() {
		if !x.Open {
			continue
		}
		if x.IP == want {
			return want
		}
		if first == "" && x.Kind != kindOther {
			first = x.IP
		}
	}
	if first != "" {
		return first
	}
	if l := localIPs(); len(l) > 0 {
		return l[0]
	}
	return "127.0.0.1"
}

// localAddrOf : l'adresse de ce PC par laquelle la demande arrive.
func localAddrOf(r *http.Request) string {
	if x, ok := r.Context().Value(http.LocalAddrContextKey).(net.Addr); ok {
		if p, err := netip.ParseAddrPort(x.String()); err == nil {
			return p.Addr().Unmap().WithZone("").String()
		}
	}
	return ""
}

// playerIP : l'adresse que ce joueur peut joindre, celle par laquelle il arrive. Le site (PHP, sur ce PC) la donne
// avec ?via=.
func (a *App) playerIP(r *http.Request) string {
	ip := localAddrOf(r)
	if v := r.URL.Query().Get("via"); v != "" && remoteIP(r).IsLoopback() {
		ip = v
	}
	if slices.Contains(localIPs(), ip) {
		return ip
	}
	return a.lanIP()
}

// closedTo : la demande arrive par une connexion coupée par l'organisateur. Ce PC lui-même passe toujours.
func (a *App) closedTo(r *http.Request) bool {
	only := a.netOnly()
	if only == "" {
		return false
	}
	ip := localAddrOf(r)
	if me := remoteIP(r); me == nil || me.IsLoopback() || me.String() == ip {
		return false
	}
	links()
	linksMu.Lock()
	k := addrKind[ip]
	linksMu.Unlock()
	if k == "" || k == only || k == kindOther {
		return false
	}
	l := a.nets()
	for _, x := range l { // câble et Wi-Fi sur le même réseau : rien à couper
		if x.IP == ip && slices.ContainsFunc(l, func(y netLink) bool { return y.Open && overlap(x, y) }) {
			return false
		}
	}
	return true
}

const closedPage = `<!DOCTYPE html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="refresh" content="15"><title>Connexion désactivée</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;box-sizing:border-box;background:#0b0e14;color:#e6e9ef;font:16px/1.6 "Segoe UI",system-ui,sans-serif;text-align:center}p{color:#9aa3b5;max-width:460px}</style><main><h1>Connexion désactivée</h1><p>%s</p></main></html>`

func (a *App) refuseClosed(w http.ResponseWriter, r *http.Request) bool {
	if !a.closedTo(r) {
		return false
	}
	w.Header().Set("Cache-Control", "no-store")
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	w.WriteHeader(http.StatusForbidden)
	fmt.Fprintf(w, closedPage, closedText(a.netOnly()))
	return true
}

func closedText(only string) string {
	if only == kindWifi {
		return "L’organisateur a réservé l’accès au Wi-Fi. Connecte-toi au Wi-Fi, puis rouvre l’adresse donnée par l’organisateur."
	}
	return "L’organisateur a réservé l’accès au câble. Branche ton PC au switch, puis rouvre l’adresse donnée par l’organisateur."
}

// netWarning : ce qui empêcherait les joueurs de se connecter.
func (a *App) netWarning() string {
	l, only := a.nets(), a.netOnly()
	var open, cable, wifi []netLink
	for _, x := range l {
		if x.Kind == kindOther {
			continue
		}
		if x.Open {
			open = append(open, x)
		}
		if x.Kind == kindCable {
			cable = append(cable, x)
		} else {
			wifi = append(wifi, x)
		}
	}
	if len(open) == 0 {
		switch only {
		case kindCable:
			return "Câble seulement, mais aucun câble réseau n'est branché : personne ne peut rejoindre."
		case kindWifi:
			return "Wi-Fi seulement, mais ce PC n'est pas connecté au Wi-Fi : personne ne peut rejoindre."
		}
		return "Aucun réseau : branche le câble du switch ou connecte ce PC au Wi-Fi."
	}
	for _, c := range cable {
		for _, w := range wifi {
			if c.gw != "" && c.gw == w.gw { // le câble est branché sur la box : c'est le même réseau
				if only != "" {
					return "Le câble et le Wi-Fi sont sur le même réseau (la box) : il n'y a rien à séparer, les joueurs des deux peuvent rejoindre."
				}
				continue
			}
			if !net.ParseIP(c.IP).IsLinkLocalUnicast() && overlap(c, w) {
				return fmt.Sprintf("Le câble (%s) et le Wi-Fi (%s) utilisent les mêmes adresses : Windows peut les confondre. Dans ton serveur DHCP et sur la carte du câble, prends une autre plage, par exemple 192.168.50.x.", c.IP, w.IP)
			}
		}
	}
	return ""
}

// ownAddrs : toutes les adresses de ce PC, IPv6 comprises.
func ownAddrs() []string {
	links()
	linksMu.Lock()
	defer linksMu.Unlock()
	l := []string{"127.0.0.1", "::1"}
	for ip := range addrKind {
		l = append(l, ip)
	}
	sort.Strings(l[2:])
	return l
}

// cutNets : les réseaux coupés, « 192.168.1.0/24 ». Un réseau que le câble et le Wi-Fi partagent (les deux sur la
// box) n'est jamais coupé : on y perdrait aussi la connexion gardée.
func (a *App) cutNets() []string {
	var out []string
	l := a.nets()
	for _, x := range l {
		if x.Open {
			continue
		}
		n := net.IPNet{IP: net.ParseIP(x.IP).To4().Mask(x.mask), Mask: x.mask}
		if n.IP == nil || slices.ContainsFunc(l, func(y netLink) bool { return y.Open && overlap(x, y) }) || slices.Contains(out, n.String()) {
			continue
		}
		out = append(out, n.String())
	}
	sort.Strings(out)
	return out
}

func overlap(x, y netLink) bool {
	xn, yn := net.IPNet{IP: net.ParseIP(x.IP), Mask: x.mask}, net.IPNet{IP: net.ParseIP(y.IP), Mask: y.mask}
	return xn.Contains(yn.IP) || yn.Contains(xn.IP)
}

const (
	cutStart = "# >>> connexion coupee par l'organisateur (gere par le programme Serveurs AnnoeuLan : ne pas modifier)"
	cutEnd   = "# <<< connexion coupee"
)

// cutBlock : la règle d'Apache pour les réseaux coupés. Ce PC passe toujours.
func cutBlock(nets []string) string {
	if len(nets) == 0 {
		return ""
	}
	// le nom du PC mène parfois à une adresse IPv6, qui ne dit pas de quelle connexion elle vient : la page d'explication
	// renvoie alors vers l'adresse en chiffres
	c := []string{"-R 'fe80::/10'", "-R 'fc00::/7'", "-R '2000::/3'"}
	for _, n := range nets {
		c = append(c, "-R '"+n+"'")
	}
	me := ""
	for _, ip := range ownAddrs() {
		n := "/128"
		if !strings.Contains(ip, ":") {
			n = "/32"
		}
		me += " && ! -R '" + ip + n + "'"
	}
	return strings.Join([]string{cutStart,
		`<If "(` + strings.Join(c, " || ") + `)` + me + ` && %{REQUEST_URI} != '/lan-admin/connexion.html'">`,
		"  Require all denied", "  ErrorDocument 403 /lan-admin/connexion.html", "</If>", cutEnd, ""}, "\r\n")
}

// syncNets tient le site au courant : une règle en tête de www\.htaccess, qu'Apache relit à chaque visite. Rien à
// redémarrer, et aucune règle quand les deux connexions sont ouvertes.
func (a *App) syncNets() error {
	d := a.siteDir()
	if d == "" {
		return nil
	}
	a.siteMu.Lock()
	defer a.siteMu.Unlock()
	f := filepath.Join(d, ".htaccess")
	b, err := os.ReadFile(f)
	if err != nil && !os.IsNotExist(err) {
		return err
	}
	old := string(b)
	rest := old
	if i := strings.Index(rest, cutStart); i >= 0 {
		j := strings.Index(rest[i:], cutEnd)
		if j < 0 {
			return errors.New("bloc abîmé dans " + f)
		}
		rest = rest[:i] + strings.TrimLeft(rest[i+j+len(cutEnd):], "\r\n")
	}
	if want := cutBlock(a.cutNets()) + rest; want != old {
		if err := replaceFile(f, []byte(want)); err != nil {
			return err
		}
	}
	return a.linkSite()
}

// watchNets suit les branchements : le site et le journal sont prévenus quand une connexion arrive ou s'en va.
func (a *App) watchNets() {
	last, failed := "?", false
	for {
		var l []string
		for _, x := range a.nets() {
			if x.Kind != kindOther {
				l = append(l, kindName(x.Kind)+" "+x.IP)
			}
		}
		now := strings.Join(l, ", ")
		if last != "?" && now != last {
			if now == "" {
				a.mon.event("warn", "", "réseau : plus aucune connexion")
			} else {
				a.mon.event("info", "", "réseau : "+now)
			}
		}
		last = now
		err := a.syncNets()
		if err != nil && !failed {
			a.mon.event("warn", "", "réseau : le site n'a pas pu être prévenu ("+err.Error()+")")
		}
		failed = err != nil
		select {
		case <-time.After(5 * time.Second):
		case <-a.quit:
			return
		}
	}
}

func kindName(k string) string {
	switch k {
	case kindCable:
		return "câble"
	case kindWifi:
		return "Wi-Fi"
	}
	return "autre carte"
}

// apiNet : les deux connexions (""), le câble seulement, ou le Wi-Fi seulement.
func (a *App) apiNet(r *http.Request) (any, error) {
	var in struct{ Net string }
	if err := body(r, &in); err != nil {
		return nil, err
	}
	if in.Net != "" && in.Net != kindCable && in.Net != kindWifi {
		return nil, bad("Connexion inconnue")
	}
	was := a.netOnly()
	if err := a.store.edit(func(c *Config) error { c.Net = in.Net; return nil }); err != nil {
		return nil, err
	}
	if was != in.Net {
		t := "réseau : câble et Wi-Fi ouverts aux joueurs"
		if in.Net != "" {
			t = "réseau : " + kindName(in.Net) + " seulement pour les joueurs"
		}
		a.mon.event("info", "", t)
	}
	if err := a.syncNets(); err != nil {
		return nil, bad("Enregistré pour les jeux, mais le site n'a pas pu être prévenu : " + err.Error())
	}
	return map[string]any{"nets": a.nets(), "net": in.Net, "netWarning": a.netWarning()}, nil
}
