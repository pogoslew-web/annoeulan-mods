package main

import "testing"

// Les parties Teeworlds restent sur 8304 à 8310, même un serveur créé sur 8313 par une ancienne version.
func TestLanPorts(t *testing.T) {
	a := testApp(t)
	g := a.games[twGame]
	if g == nil {
		t.Fatal("fiche Teeworlds absente")
	}
	if p := a.freePorts(g, "")["port"]; p != 8304 {
		t.Fatalf("premier serveur : port %d, attendu 8304", p)
	}
	a.store.edit(func(c *Config) error {
		c.Servers = append(c.Servers, &Server{ID: "tw1", Game: twGame, Ports: map[string]int{"port": 8304, "econport": 8403}},
			&Server{ID: "tw2", Game: twGame, Ports: map[string]int{"port": 8313, "econport": 8413}})
		return nil
	})
	if p := a.freePorts(g, "")["port"]; p < 8305 || p > 8310 {
		t.Fatalf("deuxième serveur : port %d, hors de 8305-8310", p)
	}
	s := a.lanPorts(a.store.get("tw2"), a.games[twGame])
	if p := s.Ports["port"]; p < 8305 || p > 8310 {
		t.Fatalf("ancien serveur sur 8313 : toujours %d après correction", p)
	}
	// même port que la partie en cours : l'autre est déplacée, celle qui tourne ne bouge pas
	a.store.edit(func(c *Config) error {
		c.Servers = append(c.Servers, &Server{ID: "tw3", Game: twGame, Ports: map[string]int{"port": 8304, "econport": 8403}})
		return nil
	})
	if p := a.lanPorts(a.store.get("tw3"), g).Ports["port"]; p != 8304 {
		t.Fatalf("aucune partie en cours : port %d, il ne devait pas changer", p)
	}
	a.lv("tw1").Run = &Run{}
	if p := a.lanPorts(a.store.get("tw3"), g).Ports["port"]; p < 8305 || p > 8310 {
		t.Fatalf("port d'une partie en cours : %d gardé", p)
	}
	if s.Ports["econport"] == 0 || s.Ports["econport"] == 8403 {
		t.Fatalf("console interne : %d (doit suivre et ne pas reprendre 8403)", s.Ports["econport"])
	}
}
