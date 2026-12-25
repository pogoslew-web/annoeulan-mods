package main

import (
	"image"
	"image/color"
	"image/png"
	"os"
	"testing"
)

// AL_ICONE=1 go test -run Icone : refait winres/icone.png (icône du programme) à partir du même dessin.
func TestIcone(t *testing.T) {
	px := iconPixels(256, false)
	if px[128*256+128]>>24 == 0 || px[0]>>24 != 0 {
		t.Fatal("dessin de l'icône inattendu")
	}
	if os.Getenv("AL_ICONE") == "" {
		return
	}
	img := image.NewRGBA(image.Rect(0, 0, 256, 256))
	for i, p := range px {
		a := uint8(p >> 24)
		img.Set(i%256, i/256, color.RGBA{uint8(p >> 16), uint8(p >> 8), uint8(p), a})
	}
	f, err := os.Create("winres/icone.png")
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	if err := png.Encode(f, img); err != nil {
		t.Fatal(err)
	}
}
