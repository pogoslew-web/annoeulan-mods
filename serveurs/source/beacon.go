package main

import (
	"log"
	"net"
	"time"
)

// Balise du réseau local : les jeux AnnoeuLan (Teeworlds AnnoeuLan) demandent en UDP, port 8302,
// s'il y a un panneau sur la LAN et si les joueurs ont le droit d'héberger une partie.
// Question : « AELAN? ». Réponse : « AELAN1 host=0 » ou « AELAN1 host=1 ».
// Sans panneau sur le réseau, le jeu marche comme d'habitude (partie entre amis chez soi).
const beaconPort = 8302

func (a *App) playerHost() bool {
	v := false
	a.store.read(func(c *Config) { v = c.PlayerHost })
	return v
}

func beaconAnswer(q []byte, allow bool) []byte {
	if len(q) < 6 || string(q[:6]) != "AELAN?" {
		return nil
	}
	if allow {
		return []byte("AELAN1 host=1")
	}
	return []byte("AELAN1 host=0")
}

// beacon répond aux jeux tant que le programme tourne ; sans le port (déjà pris), il réessaie plus tard.
func (a *App) beacon() {
	for {
		c, err := net.ListenUDP("udp4", &net.UDPAddr{Port: beaconPort})
		if err != nil {
			log.Printf("balise de la LAN : port UDP %d indisponible (%v), nouvel essai dans 1 min", beaconPort, err)
			time.Sleep(time.Minute)
			continue
		}
		buf := make([]byte, 64)
		for {
			n, from, err := c.ReadFromUDP(buf)
			if err != nil {
				if ne, ok := err.(net.Error); ok && ne.Timeout() {
					continue
				}
				break
			}
			if r := beaconAnswer(buf[:n], a.playerHost()); r != nil {
				c.WriteToUDP(r, from)
			}
		}
		c.Close()
		time.Sleep(time.Second)
	}
}
