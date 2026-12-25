package main

// Recherche du site sur la LAN quand son adresse a changé (serveur DHCP : le PC serveur peut recevoir une autre
// adresse d'une LAN à l'autre). Tout reste sur le réseau local : adresses connues, nom du PC serveur, puis les PC
// du réseau de cette carte (port du site ouvert, puis vérification que c'est bien un site Annoeu'LAN).

import (
	"context"
	"net"
	"net/url"
	"sort"
	"sync"
	"time"
)

// subnetHosts : adresses à essayer sur un réseau (au plus 1024 ; pour un grand réseau comme 169.254.0.0/16,
// seulement les 256 voisins de cette carte et 169.254.1.x).
func subnetHosts(n *net.IPNet) []string {
	ip := n.IP.To4()
	if ip == nil {
		return nil
	}
	ones, bits := n.Mask.Size()
	if bits != 32 || ones >= 31 {
		return nil
	}
	var nets []*net.IPNet
	if ones >= 22 {
		nets = []*net.IPNet{{IP: ip.Mask(n.Mask), Mask: n.Mask}}
	} else {
		m := net.CIDRMask(24, 32)
		nets = []*net.IPNet{{IP: ip.Mask(m), Mask: m}}
		if ip[0] == 169 && ip[1] == 254 && ip[2] != 1 {
			nets = append(nets, &net.IPNet{IP: net.IPv4(169, 254, 1, 0).To4(), Mask: m})
		}
	}
	var out []string
	for _, sn := range nets {
		o, _ := sn.Mask.Size()
		base := uint32(sn.IP[0])<<24 | uint32(sn.IP[1])<<16 | uint32(sn.IP[2])<<8 | uint32(sn.IP[3])
		size := uint32(1) << (32 - o)
		for i := uint32(1); i < size-1; i++ {
			v := base + i
			out = append(out, net.IPv4(byte(v>>24), byte(v>>16), byte(v>>8), byte(v)).String())
		}
	}
	return out
}

// localHosts : PC à essayer sur les réseaux privés des cartes de ce PC.
func localHosts() []string {
	ifs, _ := net.Interfaces()
	seen := map[string]bool{}
	var out []string
	for _, i := range ifs {
		if i.Flags&net.FlagUp == 0 || i.Flags&net.FlagLoopback != 0 {
			continue
		}
		as, _ := i.Addrs()
		for _, a := range as {
			n, ok := a.(*net.IPNet)
			if !ok || n.IP.To4() == nil || !(n.IP.IsPrivate() || n.IP.IsLinkLocalUnicast()) {
				continue
			}
			for _, h := range subnetHosts(n) {
				if !seen[h] {
					seen[h] = true
					out = append(out, h)
				}
			}
		}
	}
	return out
}

// sitePaths : dossiers et ports des adresses connues (« /annoeulan-mods/ », 80…), plus les dossiers habituels.
func sitePaths(known []string) (paths []string, ports []string) {
	addP := func(l *[]string, v string) {
		for _, x := range *l {
			if x == v {
				return
			}
		}
		*l = append(*l, v)
	}
	for _, k := range known {
		u, err := url.Parse(k)
		if err != nil || u.Host == "" {
			continue
		}
		addP(&paths, u.Path)
		p := u.Port()
		if p == "" {
			p = "80"
		}
		addP(&ports, p)
	}
	for _, p := range []string{"/annoeulan-mods/", "/annoeulan/", "/"} {
		addP(&paths, p)
	}
	addP(&ports, "80")
	return
}

// discover renvoie l'adresse du site qui répond (check), en essayant d'abord les adresses connues, puis les PC
// de la LAN dont le port du site est ouvert. "" si rien n'est trouvé.
func discover(known []string, hosts []string, check func(base string) bool) string {
	for _, k := range known {
		if k != "" && check(k) {
			return k
		}
	}
	paths, ports := sitePaths(known)
	type hit struct {
		i    int
		addr string
	}
	var (
		mu   sync.Mutex
		open []hit
		wg   sync.WaitGroup
		sem  = make(chan struct{}, 128)
	)
	d := net.Dialer{Timeout: 400 * time.Millisecond}
	for i, h := range hosts {
		for _, p := range ports {
			wg.Add(1)
			sem <- struct{}{}
			go func(i int, a string) {
				defer func() { <-sem; wg.Done() }()
				ctx, cancel := context.WithTimeout(context.Background(), 600*time.Millisecond)
				defer cancel()
				if c, err := d.DialContext(ctx, "tcp", a); err == nil {
					c.Close()
					mu.Lock()
					open = append(open, hit{i, a})
					mu.Unlock()
				}
			}(i, net.JoinHostPort(h, p))
		}
	}
	wg.Wait()
	sort.Slice(open, func(a, b int) bool { return open[a].i < open[b].i })
	for _, o := range open {
		host := o.addr
		if h, p, err := net.SplitHostPort(o.addr); err == nil && p == "80" {
			host = h
		}
		for _, p := range paths {
			if u := "http://" + host + p; check(u) {
				return u
			}
		}
	}
	return ""
}
