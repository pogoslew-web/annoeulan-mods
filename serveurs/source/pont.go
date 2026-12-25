package main

import (
	"context"
	"errors"
	"net"
	"net/http"
	"net/netip"
	"strings"
	"sync"
	"time"

	"github.com/coder/websocket"
)

// Pont de Teeworlds web : un navigateur ne parle pas UDP.
const (
	maxPacket  = 1400 // un paquet Teeworlds
	maxTotal   = 128  // connexions en tout : 16 joueurs par serveur, 2 au plus par page
	maxPerIP   = 16
	maxPackets = 1000 // par seconde et par connexion, une partie en demande une centaine
)

// bridge relie un WebSocket à une prise UDP de ce PC. Le navigateur choisit seulement le port,
// et seulement parmi ceux des serveurs Teeworlds : il ne peut rien atteindre d'autre.
type bridge struct {
	first, last uint16
	mu          sync.Mutex
	total       int
	perIP       map[netip.Addr]int
}

func newBridge(first, last uint16) *bridge {
	return &bridge{first: first, last: last, perIP: map[netip.Addr]int{}}
}

// playerAddr : l'adresse du PC du joueur. direct est faux quand un autre serveur web (Apache de Wamp)
// a transmis la demande : la connexion vient alors de ce PC, mais pas le joueur.
func playerAddr(r *http.Request) (addr netip.Addr, direct bool) {
	p, err := netip.ParseAddrPort(r.RemoteAddr)
	if err != nil {
		return netip.Addr{}, false
	}
	addr = p.Addr().Unmap().WithZone("")
	if f := r.Header.Values("X-Forwarded-For"); len(f) > 0 {
		// la dernière adresse est celle que le relais a vue lui-même
		l := strings.Split(f[len(f)-1], ",")
		if a, err := netip.ParseAddr(strings.TrimSpace(l[len(l)-1])); err == nil && addr.IsLoopback() {
			return a.Unmap().WithZone(""), false
		}
		return addr, false
	}
	return addr, true
}

// localAddr : l'adresse que le serveur Teeworlds voit pour ce joueur. Une par PC, pour que les
// exclusions et la limite de joueurs par PC marchent, et jamais 127.0.0.1 pour un autre PC :
// le serveur de jeu donne des droits d'organisateur au PC serveur.
func localAddr(player netip.Addr, direct bool) netip.Addr {
	if player.IsLoopback() && direct {
		return netip.AddrFrom4([4]byte{127, 0, 0, 1})
	}
	b := player.As16()
	x, y, z := b[13], b[14], b[15]
	if !player.Is4() {
		for i := 0; i < 13; i++ { // IPv6 : tous les octets comptent
			x, y, z = y^b[i], z, x*31+b[i]
		}
	}
	x |= 128
	if x == 255 && y == 255 && z == 255 {
		z = 254 // l'adresse de diffusion
	}
	return netip.AddrFrom4([4]byte{127, x, y, z})
}

func (b *bridge) enter(a netip.Addr) bool {
	b.mu.Lock()
	defer b.mu.Unlock()
	if b.total >= maxTotal || b.perIP[a] >= maxPerIP {
		return false
	}
	b.total++
	b.perIP[a]++
	return true
}

func (b *bridge) leave(a netip.Addr) {
	b.mu.Lock()
	defer b.mu.Unlock()
	b.total--
	if b.perIP[a]--; b.perIP[a] <= 0 {
		delete(b.perIP, a)
	}
}

func (b *bridge) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	player, direct := playerAddr(r)
	if !player.IsValid() || !b.enter(player) {
		http.Error(w, "Trop de connexions", http.StatusServiceUnavailable)
		return
	}
	defer b.leave(player)

	// Accept refuse les pages d'un autre site (en-tête Origin)
	ws, err := websocket.Accept(w, r, &websocket.AcceptOptions{CompressionMode: websocket.CompressionDisabled})
	if err != nil {
		return
	}
	defer ws.CloseNow()
	ws.SetReadLimit(maxPacket + 2)

	udp, err := net.ListenUDP("udp4", net.UDPAddrFromAddrPort(netip.AddrPortFrom(localAddr(player, direct), 0)))
	if err != nil {
		ws.Close(websocket.StatusInternalError, "UDP")
		return
	}
	defer udp.Close()
	udp.SetReadBuffer(1 << 18)

	ctx, cancel := context.WithCancel(r.Context())
	defer cancel()
	go func() {
		defer cancel()
		b.toPlayer(ctx, ws, udp)
	}()
	go keepAlive(ctx, cancel, ws)
	b.toServer(ctx, ws, udp)
}

// toServer : du navigateur vers le serveur de jeu.
func (b *bridge) toServer(ctx context.Context, ws *websocket.Conn, udp *net.UDPConn) {
	second, count := time.Now(), 0
	for {
		t, m, err := ws.Read(ctx)
		if err != nil {
			return
		}
		if t != websocket.MessageBinary || len(m) < 3 {
			continue
		}
		if now := time.Now(); now.Sub(second) >= time.Second {
			second, count = now, 0
		}
		if count++; count > maxPackets {
			continue
		}
		port := uint16(m[0])<<8 | uint16(m[1])
		if port < b.first || port > b.last {
			continue
		}
		udp.WriteToUDPAddrPort(m[2:], netip.AddrPortFrom(netip.AddrFrom4([4]byte{127, 0, 0, 1}), port))
	}
}

// toPlayer : du serveur de jeu vers le navigateur.
func (b *bridge) toPlayer(ctx context.Context, ws *websocket.Conn, udp *net.UDPConn) {
	buf := make([]byte, 2+2048)
	for {
		n, from, err := udp.ReadFromUDPAddrPort(buf[2:])
		if err != nil {
			if errors.Is(err, net.ErrClosed) || ctx.Err() != nil {
				return
			}
			// Windows : « personne n'écoute sur ce port », normal pendant la recherche des parties
			time.Sleep(time.Millisecond)
			continue
		}
		port := from.Port()
		if !from.Addr().Unmap().IsLoopback() || port < b.first || port > b.last {
			continue
		}
		buf[0], buf[1] = byte(port>>8), byte(port)
		wctx, done := context.WithTimeout(ctx, 5*time.Second)
		err = ws.Write(wctx, websocket.MessageBinary, buf[:2+n])
		done()
		if err != nil {
			return
		}
	}
}

// keepAlive ferme la connexion d'un PC éteint ou débranché.
func keepAlive(ctx context.Context, cancel func(), ws *websocket.Conn) {
	for {
		select {
		case <-ctx.Done():
			return
		case <-time.After(15 * time.Second):
		}
		pctx, done := context.WithTimeout(ctx, 15*time.Second)
		err := ws.Ping(pctx)
		done()
		if err != nil {
			cancel()
			return
		}
	}
}
