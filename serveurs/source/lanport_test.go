package main

import "testing"

// Teeworlds ne cherche ses parties « Réseau local » que sur 8303 à 8310 : un deuxième serveur doit rester dedans.
func TestLanPorts(t *testing.T) {
	a := testApp(t)
	g := a.games["teeworlds"]
	if g == nil {
		t.Fatal("fiche Teeworlds absente")
	}
	if p := a.freePorts(g, "")["port"]; p != 8303 {
		t.Fatalf("premier serveur : port %d, attendu 8303", p)
	}
	a.store.edit(func(c *Config) error {
		c.Servers = append(c.Servers, &Server{ID: "tw1", Game: "teeworlds", Ports: map[string]int{"port": 8303, "econport": 8403}},
			&Server{ID: "tw2", Game: "teeworldsae", Ports: map[string]int{"port": 8313, "econport": 8413}})
		return nil
	})
	if p := a.freePorts(g, "")["port"]; p < 8304 || p > 8310 {
		t.Fatalf("deuxième serveur : port %d, hors de 8303-8310", p)
	}
	s := a.lanPorts(a.store.get("tw2"), a.games["teeworldsae"])
	if p := s.Ports["port"]; p < 8304 || p > 8310 {
		t.Fatalf("ancien serveur sur 8313 : toujours %d après correction", p)
	}
	if s.Ports["econport"] == 0 || s.Ports["econport"] == 8403 {
		t.Fatalf("console interne : %d (doit suivre et ne pas reprendre 8403)", s.Ports["econport"])
	}
}
