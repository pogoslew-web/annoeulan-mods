package main

import (
	"log"
	"net"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Balise du réseau local : les jeux AnnoeuLan (Teeworlds AnnoeuLan) demandent en UDP, port 8302,
// s'il y a un panneau sur la LAN et si les joueurs ont le droit d'héberger une partie.
// Question : « AELAN? ». Réponse : « AELAN1 host=0 » ou « AELAN1 host=1 », suivie de « tw=N » quand le PC
// serveur a le zip Teeworlds AnnoeuLan : N est son numéro de version (data/annoeulan-version.txt), le jeu
// d'un joueur plus ancien lui propose de télécharger le nouveau sur le site de la LAN.
// Sans panneau sur le réseau, le jeu marche comme d'habitude (partie entre amis chez soi).
const beaconPort = 8302

func (a *App) playerHost() bool {
	v := false
	a.store.read(func(c *Config) { v = c.PlayerHost })
	return v
}

func beaconAnswer(q []byte, allow bool, tw int) []byte {
	if len(q) < 6 || string(q[:6]) != "AELAN?" {
		return nil
	}
	r := "AELAN1 host=0"
	if allow {
		r = "AELAN1 host=1"
	}
	if tw > 0 {
		r += " tw=" + strconv.Itoa(tw)
	}
	return []byte(r)
}

// twBuild : la plus récente version de Teeworlds AnnoeuLan installée sur ce PC (0 : aucune), relue toutes les 30 s.
var twCache struct {
	sync.Mutex
	at time.Time
	v  int
}

func (a *App) twBuild() int {
	twCache.Lock()
	defer twCache.Unlock()
	if time.Since(twCache.at) < 30*time.Second {
		return twCache.v
	}
	var dirs []string
	a.store.read(func(c *Config) { dirs = append(dirs, c.Installs["teeworldsae"]...) })
	best := 0
	for _, d := range dirs {
		b, err := os.ReadFile(filepath.Join(d, "data", "annoeulan-version.txt"))
		if n, _ := strconv.Atoi(strings.TrimSpace(strings.TrimPrefix(string(b), "\ufeff"))); err == nil && n > best && n < 1e6 {
			best = n
		}
	}
	twCache.at, twCache.v = time.Now(), best
	return best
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
			if r := beaconAnswer(buf[:n], a.playerHost(), a.twBuild()); r != nil {
				c.WriteToUDP(r, from)
			}
		}
		c.Close()
		time.Sleep(time.Second)
	}
}
