package main

import "math"

// iconPixels dessine l'icône (bulle de chat bleu-violet, trois points blancs) en n×n pixels,
// au format BGRA prémultiplié ; unread : pastille rouge en haut à droite. Sert à l'icône près de l'horloge
// et, via winres/icone.go, à l'icône du programme.
func iconPixels(n int, unread bool) []uint32 {
	px := make([]uint32, n*n)
	f := float64(n)
	// formes : rectangle arrondi (bulle) + petite pointe en bas à gauche
	inRound := func(x, y, x0, y0, x1, y1, rad float64) float64 {
		cx := math.Max(x0+rad, math.Min(x, x1-rad))
		cy := math.Max(y0+rad, math.Min(y, y1-rad))
		d := math.Hypot(x-cx, y-cy) - rad
		return math.Max(0, math.Min(1, 0.5-d))
	}
	img := make([][4]float64, n*n) // r g b a non prémultipliés
	blend := func(i int, r, g, b, a float64) {
		p := &img[i]
		na := a + p[3]*(1-a)
		if na > 0 {
			p[0] = (r*a + p[0]*p[3]*(1-a)) / na
			p[1] = (g*a + p[1]*p[3]*(1-a)) / na
			p[2] = (b*a + p[2]*p[3]*(1-a)) / na
		}
		p[3] = na
	}
	for y := 0; y < n; y++ {
		for x := 0; x < n; x++ {
			fx, fy := float64(x)+0.5, float64(y)+0.5
			a := inRound(fx, fy, f*0.06, f*0.1, f*0.94, f*0.74, f*0.2)
			// pointe
			tx, ty := (fx-f*0.2)/(f*0.22), (fy-f*0.66)/(f*0.26)
			if tx >= 0 && ty >= 0 && tx+ty <= 1 && ty <= 1 {
				a = math.Max(a, 1)
			}
			t := fy / f
			blend(y*n+x, 122+(167-122)*t, 162+(139-162)*t, 255+(250-255)*t, a)
			for k := 0; k < 3; k++ {
				dx := f*(0.31+0.19*float64(k)) - fx
				dy := f*0.42 - fy
				d := math.Hypot(dx, dy) - f*0.075
				if v := math.Max(0, math.Min(1, 0.5-d)); v > 0 {
					blend(y*n+x, 255, 255, 255, v*a)
				}
			}
			if unread {
				d := math.Hypot(fx-f*0.8, fy-f*0.2) - f*0.2
				if v := math.Max(0, math.Min(1, 0.5-d)); v > 0 {
					blend(y*n+x, 239, 68, 68, v)
				}
			}
		}
	}
	for i, p := range img {
		a := p[3]
		px[i] = uint32(a*255)<<24 | uint32(p[0]*a)<<16 | uint32(p[1]*a)<<8 | uint32(p[2]*a)
	}
	return px
}
