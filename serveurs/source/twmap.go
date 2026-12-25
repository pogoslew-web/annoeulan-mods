package main

// Aperçu des cartes Teeworlds : le fichier .map est lu et la carte dessinée en petit,
// avec les vraies textures du jeu (data/mapres). Rien ne vient d'internet.

import (
	"bytes"
	"compress/zlib"
	"crypto/sha1"
	"encoding/binary"
	"encoding/hex"
	"errors"
	"fmt"
	"image"
	"image/color"
	"image/png"
	"io"
	"math"
	"net/http"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
)

type twFile struct {
	items map[int][][]int32 // type -> contenu de chaque élément
	raw   [][]byte          // blocs de données encore compressés
	sizes []int32           // taille décompressée de chaque bloc
	v4    bool
}

const twMaxFile = 64 << 20

func le32(b []byte, i int) int32 { return int32(binary.LittleEndian.Uint32(b[i*4:])) }

func readTwFile(p string) (*twFile, error) {
	st, err := os.Stat(p)
	if err != nil || st.Size() > twMaxFile {
		return nil, errors.New("carte illisible")
	}
	b, err := os.ReadFile(p)
	if err != nil || len(b) < 36 {
		return nil, errors.New("carte illisible")
	}
	if s := string(b[:4]); s != "DATA" && s != "ATAD" {
		return nil, errors.New("ce n'est pas une carte Teeworlds")
	}
	ver := le32(b, 1)
	if ver != 3 && ver != 4 {
		return nil, errors.New("version de carte inconnue")
	}
	nTypes, nItems, nData, itemSize, dataSize := int(le32(b, 4)), int(le32(b, 5)), int(le32(b, 6)), int(le32(b, 7)), int(le32(b, 8))
	if nTypes < 0 || nItems < 0 || nData < 0 || itemSize < 0 || dataSize < 0 || nTypes > 1<<16 || nItems > 1<<20 || nData > 1<<20 {
		return nil, errors.New("carte abîmée")
	}
	pos := 36 + nTypes*12
	offItems := pos
	pos += nItems * 4
	offData := pos
	pos += nData * 4
	offSizes := pos
	if ver == 4 {
		pos += nData * 4
	}
	itemsAt, dataAt := pos, pos+itemSize
	if dataAt+dataSize > len(b) || itemsAt > len(b) {
		return nil, errors.New("carte abîmée")
	}
	f := &twFile{items: map[int][][]int32{}, v4: ver == 4}
	for i := 0; i < nItems; i++ {
		o := itemsAt + int(binary.LittleEndian.Uint32(b[offItems+i*4:]))
		if o < itemsAt || o+8 > dataAt {
			return nil, errors.New("carte abîmée")
		}
		typ := int(binary.LittleEndian.Uint32(b[o:]) >> 16)
		n := int(binary.LittleEndian.Uint32(b[o+4:]))
		if n < 0 || o+8+n > dataAt {
			return nil, errors.New("carte abîmée")
		}
		v := make([]int32, n/4)
		for j := range v {
			v[j] = int32(binary.LittleEndian.Uint32(b[o+8+j*4:]))
		}
		f.items[typ] = append(f.items[typ], v)
	}
	for i := 0; i < nData; i++ {
		s := int(binary.LittleEndian.Uint32(b[offData+i*4:]))
		e := dataSize
		if i+1 < nData {
			e = int(binary.LittleEndian.Uint32(b[offData+(i+1)*4:]))
		}
		if s < 0 || e < s || e > dataSize {
			return nil, errors.New("carte abîmée")
		}
		f.raw = append(f.raw, b[dataAt+s:dataAt+e])
		if ver == 4 {
			f.sizes = append(f.sizes, le32(b, offSizes/4+i))
		}
	}
	return f, nil
}

func (f *twFile) data(i int32, max int) []byte {
	if i < 0 || int(i) >= len(f.raw) {
		return nil
	}
	if !f.v4 {
		return f.raw[i]
	}
	if n := f.sizes[i]; n < 0 || int(n) > max {
		return nil
	}
	z, err := zlib.NewReader(bytes.NewReader(f.raw[i]))
	if err != nil {
		return nil
	}
	defer z.Close()
	out, err := io.ReadAll(io.LimitReader(z, int64(max)+1))
	if err != nil || len(out) > max {
		return nil
	}
	return out
}

// tuile de 64 × 64 réduite à s × s points, pour chaque numéro de tuile d'une texture
type tileset struct {
	tiles [256][]color.NRGBA
}

func loadTileset(img image.Image, s int) *tileset {
	b := img.Bounds()
	tw, th := b.Dx()/16, b.Dy()/16
	if tw < 1 || th < 1 {
		return nil
	}
	t := &tileset{}
	for n := 1; n < 256; n++ {
		x0, y0 := b.Min.X+(n%16)*tw, b.Min.Y+(n/16)*th
		px := make([]color.NRGBA, s*s)
		for py := 0; py < s; py++ {
			for qx := 0; qx < s; qx++ {
				var r, g, bl, a, c float64
				for yy := y0 + py*th/s; yy < y0+(py+1)*th/s; yy += max(1, th/s/4) {
					for xx := x0 + qx*tw/s; xx < x0+(qx+1)*tw/s; xx += max(1, tw/s/4) {
						k := color.NRGBAModel.Convert(img.At(xx, yy)).(color.NRGBA)
						al := float64(k.A) / 255
						r += float64(k.R) * al
						g += float64(k.G) * al
						bl += float64(k.B) * al
						a += al
						c++
					}
				}
				if a > 0 {
					px[py*s+qx] = color.NRGBA{uint8(r / a), uint8(g / a), uint8(bl / a), uint8(255 * a / c)}
				}
			}
		}
		t.tiles[n] = px
	}
	return t
}

// renderTwMap dessine la carte ; mapres est le dossier des textures du jeu (data/mapres).
func renderTwMap(p, mapres string) (image.Image, error) {
	f, err := readTwFile(p)
	if err != nil {
		return nil, err
	}
	type layer struct {
		w, h, img, data, ver int32
		col                  [4]int32
		game                 bool
		ox, oy               int
	}
	var tiles []layer
	var game *layer
	bg := color.NRGBA{0x5a, 0x80, 0xb8, 255} // ciel par défaut du jeu
	bgSet := false
	layers := f.items[5]
	for _, g := range f.items[4] {
		if len(g) < 7 {
			continue
		}
		ox, oy, parx, pary, start, num := g[1], g[2], g[3], g[4], int(g[5]), int(g[6])
		for i := start; i < start+num && i >= 0 && i < len(layers); i++ {
			l := layers[i]
			if len(l) < 3 {
				continue
			}
			switch l[1] {
			case 2: // tuiles
				if len(l) < 15 {
					continue
				}
				x := layer{w: l[4], h: l[5], col: [4]int32{l[7], l[8], l[9], l[10]}, img: l[13], data: l[14], ver: l[3], game: l[6]&1 != 0, ox: int(ox) / 32, oy: int(oy) / 32}
				if x.game {
					game = &x
				}
				if parx == 100 && pary == 100 && !x.game {
					tiles = append(tiles, x)
				}
			case 3: // formes : la première sans texture donne la couleur du ciel
				if bgSet || len(l) < 7 || l[6] != -1 {
					continue
				}
				q := f.data(l[5], 1<<22)
				if len(q) >= 152 {
					var r, gg, b float64
					for c := 0; c < 4; c++ {
						r += float64(le32(q, 10+c*4))
						gg += float64(le32(q, 11+c*4))
						b += float64(le32(q, 12+c*4))
					}
					bg, bgSet = color.NRGBA{uint8(min(255, r/4)), uint8(min(255, gg/4)), uint8(min(255, b/4)), 255}, true
				}
			}
		}
	}
	if game == nil || game.w <= 0 || game.h <= 0 || game.w > 4000 || game.h > 4000 {
		return nil, errors.New("carte sans couche de jeu")
	}
	W, H := int(game.w), int(game.h)
	s := max(1, min(8, int(math.Floor(900/math.Max(float64(W), float64(H))))))
	out := image.NewNRGBA(image.Rect(0, 0, W*s, H*s))
	for i := 0; i < len(out.Pix); i += 4 {
		out.Pix[i], out.Pix[i+1], out.Pix[i+2], out.Pix[i+3] = bg.R, bg.G, bg.B, 255
	}
	decode := func(l *layer) []byte { // 4 octets par tuile ; à partir de la version 4, « skip » répète la tuile
		n := int(l.w * l.h)
		d := f.data(l.data, n*4)
		if d == nil {
			return nil
		}
		if l.ver < 4 || len(d) == n*4 {
			if len(d) < n*4 {
				return nil
			}
			return d
		}
		o := make([]byte, 0, n*4)
		for i := 0; i+3 < len(d) && len(o) < n*4; i += 4 {
			for k := 0; k <= int(d[i+2]) && len(o) < n*4; k++ {
				o = append(o, d[i], d[i+1], 0, 0)
			}
		}
		if len(o) < n*4 {
			return nil
		}
		return o
	}
	sets := map[int32]*tileset{}
	getSet := func(n int32) *tileset {
		if t, ok := sets[n]; ok {
			return t
		}
		var t *tileset
		if im := f.items[2]; n >= 0 && int(n) < len(im) && len(im[n]) >= 6 {
			it := im[n]
			if it[3] != 0 { // texture du jeu, par son nom
				if name := strings.TrimRight(string(f.data(it[4], 256)), "\x00"); name != "" && !strings.ContainsAny(name, `/\.:`) {
					if r, err := os.Open(filepath.Join(mapres, name+".png")); err == nil {
						if img, err := png.Decode(io.LimitReader(r, 32<<20)); err == nil {
							t = loadTileset(img, s)
						}
						r.Close()
					}
				}
			} else if w, h := int(it[1]), int(it[2]); w > 0 && h > 0 && w <= 4096 && h <= 4096 { // texture rangée dans la carte
				rgba := len(it) < 7 || it[6] == 1
				bpp := 3
				if rgba {
					bpp = 4
				}
				if d := f.data(it[5], w*h*bpp); len(d) == w*h*bpp {
					img := image.NewNRGBA(image.Rect(0, 0, w, h))
					for i := 0; i < w*h; i++ {
						copy(img.Pix[i*4:], d[i*bpp:i*bpp+3])
						img.Pix[i*4+3] = 255
						if rgba {
							img.Pix[i*4+3] = d[i*4+3]
						}
					}
					t = loadTileset(img, s)
				}
			}
		}
		sets[n] = t
		return t
	}
	blend := func(x, y int, c color.NRGBA, tint [4]int32) {
		a := float64(c.A) / 255 * float64(tint[3]) / 255
		if a <= 0 {
			return
		}
		i := out.PixOffset(x, y)
		for k, v := range []float64{float64(c.R) * float64(tint[0]) / 255, float64(c.G) * float64(tint[1]) / 255, float64(c.B) * float64(tint[2]) / 255} {
			out.Pix[i+k] = uint8(float64(out.Pix[i+k])*(1-a) + math.Min(255, v)*a)
		}
	}
	drawn := false
	for i := range tiles {
		l := &tiles[i]
		ts := getSet(l.img)
		d := decode(l)
		if ts == nil || d == nil {
			continue
		}
		for ty := 0; ty < int(l.h); ty++ {
			for tx := 0; tx < int(l.w); tx++ {
				k := (ty*int(l.w) + tx) * 4
				n, fl := d[k], d[k+1]
				X, Y := tx+l.ox, ty+l.oy
				if n == 0 || X < 0 || Y < 0 || X >= W || Y >= H || ts.tiles[n] == nil {
					continue
				}
				drawn = true
				for py := 0; py < s; py++ {
					for px := 0; px < s; px++ {
						sx, sy := px, py
						if fl&8 != 0 { // rotation d'un quart de tour
							sx, sy = sy, s-1-sx
						}
						if fl&1 != 0 {
							sy = s - 1 - sy
						}
						if fl&2 != 0 {
							sx = s - 1 - sx
						}
						blend(X*s+px, Y*s+py, ts.tiles[n][sy*s+sx], l.col)
					}
				}
			}
		}
	}
	if !drawn { // textures absentes : le plan des murs suffit
		if d := decode(game); d != nil {
			for y := 0; y < H; y++ {
				for x := 0; x < W; x++ {
					c, ok := map[byte]color.NRGBA{1: {0x3a, 0x30, 0x2a, 255}, 2: {0xc0, 0x40, 0x40, 255}, 3: {0x60, 0x66, 0x70, 255}}[d[(y*W+x)*4]]
					if !ok {
						continue
					}
					for py := 0; py < s; py++ {
						for px := 0; px < s; px++ {
							out.SetNRGBA(x*s+px, y*s+py, c)
						}
					}
				}
			}
		}
	}
	return out, nil
}

var mapImgMu sync.Mutex // un dessin à la fois : le PC serveur reste fluide

// serveMapImg envoie l'aperçu d'une carte (dessiné une fois, puis gardé dans le dossier des données).
func (a *App) serveMapImg(w http.ResponseWriter, r *http.Request) {
	if err := a.allow(r, admin); err != nil {
		var he httpError
		if errors.As(err, &he) {
			http.Error(w, he.msg, he.code)
		} else {
			http.Error(w, "demande refusée", 403)
		}
		return
	}
	q := r.URL.Query()
	g, in, name := a.games[q.Get("game")], q.Get("install"), q.Get("map")
	if g == nil || g.Maps == nil || g.Maps.Preview != "teeworlds" || !a.registered(g.ID, in) || !slices.Contains(g.maps(in), name) {
		http.NotFound(w, r)
		return
	}
	var file string
	var st os.FileInfo
	for _, p := range g.Maps.Files {
		f := filepath.Join(in, filepath.FromSlash(strings.Replace(p, "*", name, 1)))
		if i, err := os.Stat(f); err == nil && i.Mode().IsRegular() {
			file, st = f, i
			break
		}
	}
	if file == "" {
		http.NotFound(w, r)
		return
	}
	sum := sha1.Sum([]byte(fmt.Sprintf("v1|%s|%d|%d", file, st.Size(), st.ModTime().UnixNano())))
	dir := filepath.Join(a.store.dir, "apercus")
	cached := filepath.Join(dir, hex.EncodeToString(sum[:])+".png")
	b, err := os.ReadFile(cached)
	if err != nil {
		mapImgMu.Lock()
		if b, err = os.ReadFile(cached); err != nil { // peut-être dessinée pendant l'attente
			var img image.Image
			if img, err = renderTwMap(file, filepath.Join(filepath.Dir(filepath.Dir(file)), "mapres")); err == nil {
				var buf bytes.Buffer
				if err = png.Encode(&buf, img); err == nil {
					b = buf.Bytes()
					os.MkdirAll(dir, 0o755)
					tmp := cached + ".tmp"
					if os.WriteFile(tmp, b, 0o644) == nil {
						os.Rename(tmp, cached)
					}
				}
			}
		}
		mapImgMu.Unlock()
		if err != nil {
			http.NotFound(w, r)
			return
		}
	}
	w.Header().Set("Content-Type", "image/png")
	w.Header().Set("Cache-Control", "private, max-age=86400")
	w.Write(b)
}

// flagMaps : les cartes qui ont les deux drapeaux, les seules où la capture du drapeau se joue.
func (g *Game) flagMaps(root string) []string {
	out := []string{}
	if g.Maps == nil || g.Maps.Preview != "teeworlds" || root == "" {
		return out
	}
	for _, m := range g.maps(root) {
		p := filepath.Join(root, "data", "maps", m+".map")
		st, err := os.Stat(p)
		if err != nil {
			continue
		}
		k := fmt.Sprint(p, st.Size(), st.ModTime().UnixNano())
		v, ok := twFlags.Load(k)
		if !ok {
			v = twHasFlags(p)
			twFlags.Store(k, v)
		}
		if v.(bool) {
			out = append(out, m)
		}
	}
	return out
}

var twFlags sync.Map

func twHasFlags(p string) bool {
	f, err := readTwFile(p)
	if err != nil {
		return false
	}
	for _, l := range f.items[5] {
		if len(l) < 15 || l[1] != 2 || l[6]&1 == 0 { // calque du jeu
			continue
		}
		red, blue := false, false
		d := f.data(l[14], 64<<20)
		for i := 0; i+3 < len(d); i += 4 {
			red, blue = red || d[i] == 194, blue || d[i] == 195
		}
		return red && blue
	}
	return false
}
