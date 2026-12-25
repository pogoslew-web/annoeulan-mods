package main

import (
	"context"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"
)

// fakeNets remplace les cartes réseau : « nom type adresse/masque passerelle ».
func fakeNets(t *testing.T, l ...string) {
	set := func(f func() []rawAddr) {
		linksMu.Lock()
		readNets, linksAt = f, time.Time{}
		linksMu.Unlock()
	}
	set(func() []rawAddr {
		var out []rawAddr
		for _, x := range l {
			p := strings.Fields(x + " -")
			ip, n, err := net.ParseCIDR(p[2])
			if err != nil {
				panic(err)
			}
			out = append(out, rawAddr{p[0], nic{p[1], strings.Trim(p[3], "-")}, &net.IPNet{IP: ip, Mask: n.Mask}})
		}
		return out
	})
	t.Cleanup(func() { set(systemNets) })
}

func from(local, remote, path string) *http.Request {
	r := httptest.NewRequest("GET", "http://"+net.JoinHostPort(local, "8090")+path, nil)
	r.RemoteAddr = net.JoinHostPort(remote, "5000")
	return r.WithContext(context.WithValue(r.Context(), http.LocalAddrContextKey, net.Addr(&net.TCPAddr{IP: net.ParseIP(local), Port: 80})))
}

func TestNets(t *testing.T) {
	a := testApp(t)
	fakeNets(t, "Wi-Fi wifi 192.168.1.20/24 192.168.1.1", "VirtualBox autre 192.168.56.1/24", "Ethernet cable 192.168.50.1/24", "Ethernet cable fe80::1/64", "Wi-Fi wifi fe80::2/64")
	if l := localIPs(); !slices.Equal(l, []string{"192.168.50.1", "192.168.1.20", "192.168.56.1"}) {
		t.Fatal(l)
	}
	cable, wifi := from("192.168.50.1", "192.168.50.7", "/"), from("192.168.1.20", "192.168.1.33", "/")
	// chacun reçoit l'adresse par laquelle il arrive ; rien n'est coupé au départ
	if a.playerIP(cable) != "192.168.50.1" || a.playerIP(wifi) != "192.168.1.20" || a.closedTo(cable) || a.closedTo(wifi) || a.netWarning() != "" {
		t.Fatal(a.playerIP(cable), a.playerIP(wifi), a.netWarning())
	}
	// le site demande depuis ce PC ; un joueur ne peut pas choisir
	if x := a.playerIP(from("127.0.0.1", "127.0.0.1", "/api/public?via=192.168.1.20")); x != "192.168.1.20" {
		t.Fatal(x)
	}
	if x := a.playerIP(from("127.0.0.1", "127.0.0.1", "/api/public?via=8.8.8.8")); x != "192.168.50.1" {
		t.Fatal(x)
	}
	if x := a.playerIP(from("192.168.50.1", "192.168.50.7", "/api/public?via=192.168.1.20")); x != "192.168.50.1" {
		t.Fatal(x)
	}
	set := func(v string) { a.store.edit(func(c *Config) error { c.Net = v; return nil }) }
	set(kindCable)
	if a.closedTo(cable) || !a.closedTo(wifi) || !a.closedTo(from("fe80::2", "fe80::99", "/")) || a.closedTo(from("fe80::1", "fe80::99", "/")) || a.lanIP() != "192.168.50.1" {
		t.Fatal("câble seulement")
	}
	if a.closedTo(from("192.168.1.20", "192.168.1.20", "/")) || a.closedTo(from("127.0.0.1", "127.0.0.1", "/")) {
		t.Fatal("le PC serveur est coupé de lui-même")
	}
	w := httptest.NewRecorder()
	if a.routes().ServeHTTP(w, from("192.168.1.20", "192.168.1.33", "/")); w.Code != 403 || !strings.Contains(w.Body.String(), "au câble") {
		t.Fatal(w.Code)
	}
	set(kindWifi)
	if !a.closedTo(cable) || a.closedTo(wifi) || a.lanIP() != "192.168.1.20" {
		t.Fatal("Wi-Fi seulement", a.lanIP())
	}
	fakeNets(t, "Ethernet cable 192.168.50.1/24")
	if !strings.Contains(a.netWarning(), "Wi-Fi seulement") {
		t.Fatal(a.netWarning())
	}
	set("")
	fakeNets(t, "Fibre cable 82.64.1.2/24", "Ethernet cable 169.254.7.7/16")
	if n := a.nets(); n[0].IP != "169.254.7.7" || n[1].Kind != kindOther { // jamais une adresse d'internet
		t.Fatal(n)
	}
	fakeNets(t, "Ethernet cable 192.168.1.1/24", "Wi-Fi wifi 192.168.1.20/24 192.168.1.254")
	if !strings.Contains(a.netWarning(), "mêmes adresses") {
		t.Fatal(a.netWarning())
	}
	fakeNets(t, "Ethernet cable 192.168.1.10/24 192.168.1.254", "Wi-Fi wifi 192.168.1.20/24 192.168.1.254")
	if a.netWarning() != "" { // les deux sur la box
		t.Fatal(a.netWarning())
	}
}

func TestSyncNets(t *testing.T) {
	a := testApp(t)
	www := t.TempDir()
	data := filepath.Join(www, "lan-admin", "data")
	os.MkdirAll(data, 0o755)
	os.WriteFile(filepath.Join(www, "lan-admin", "index.php"), []byte("x"), 0o644)
	a.store.edit(func(c *Config) error { c.WWW, c.Net = www, kindCable; return nil })
	ht := filepath.Join(www, ".htaccess")
	const mine = "# à moi\r\nOptions -Indexes\r\n"
	os.WriteFile(ht, []byte(mine), 0o644)
	read := func() string { b, _ := os.ReadFile(ht); return string(b) }
	fakeNets(t, "Ethernet cable 192.168.50.1/24", "Wi-Fi wifi 192.168.1.20/24")
	for range 2 {
		if err := a.syncNets(); err != nil || strings.Count(read(), "-R '192.168.1.0/24'") != 1 || strings.Contains(read(), "50.0/24") || !strings.HasSuffix(read(), mine) {
			t.Fatal(err, read())
		}
	}
	fakeNets(t, "Ethernet cable 192.168.50.1/24", "Wi-Fi wifi 192.168.7.77/24") // une autre box
	if a.syncNets(); strings.Contains(read(), "192.168.1.0") || !strings.Contains(read(), "-R '192.168.7.0/24'") {
		t.Fatal("nouvelle adresse Wi-Fi pas suivie", read())
	}
	fakeNets(t, "Ethernet cable 192.168.7.10/24", "Wi-Fi wifi 192.168.7.77/24") // les deux sur la même box
	if a.syncNets(); read() != mine {
		t.Fatal("le réseau gardé serait coupé", read())
	}
	a.store.edit(func(c *Config) error { c.Net = ""; return nil })
	fakeNets(t, "Ethernet cable 192.168.50.1/24", "Wi-Fi wifi 192.168.1.20/24")
	if a.syncNets(); read() != mine {
		t.Fatal("Wi-Fi rouvert mais encore coupé sur le site", read())
	}
}
