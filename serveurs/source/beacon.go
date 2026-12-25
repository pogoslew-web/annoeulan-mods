package main

import (
	"log"
	"net"
	"time"
)

// Balise du réseau local : Teeworlds se joue dans le navigateur. Les anciens teeworlds.exe encore présents chez des
// joueurs demandent en UDP, port 8302, s'ils peuvent héberger une partie. Question : « AELAN? ». Réponse : non.
const beaconPort = 8302

func beaconAnswer(q []byte) []byte {
	if len(q) < 6 || string(q[:6]) != "AELAN?" {
		return nil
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
			if r := beaconAnswer(buf[:n]); r != nil {
				c.WriteToUDP(r, from)
			}
		}
		c.Close()
		time.Sleep(time.Second)
	}
}
