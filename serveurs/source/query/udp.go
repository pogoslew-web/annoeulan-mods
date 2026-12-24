package query

import (
	"bytes"
	"context"
	"encoding/binary"
	"errors"
	"strconv"
	"strings"
)

func atoi(s string) int {
	n, err := strconv.Atoi(strings.TrimSpace(s))
	if err != nil {
		f, _ := strconv.ParseFloat(strings.TrimSpace(s), 64)
		return int(f)
	}
	return n
}
func yes(s string) bool {
	s = strings.ToLower(strings.TrimSpace(s))
	return s == "1" || s == "true" || s == "yes"
}

// ---- Source, GoldSrc et tous les jeux Steam (A2S)

func a2sAsk(u *udp, req []byte, want byte) ([]byte, error) {
	b, err := u.ask(req)
	for i := 0; err == nil; i++ {
		if i > 40 {
			return nil, errors.New("trop de réponses")
		}
		if len(b) < 5 {
			return nil, errShort
		}
		if binary.LittleEndian.Uint32(b) == 0xfffffffe {
			if b, err = a2sJoin(u, b); err != nil {
				return nil, err
			}
			continue
		}
		switch b[4] {
		case want:
			return b[5:], nil
		case 'A':
			if len(b) < 9 {
				return nil, errShort
			}
			r := append([]byte{}, req...)
			if req[4] == 'T' {
				r = append(r[:min(len(r), 25)], b[5:9]...)
			} else {
				copy(r[5:], b[5:9])
			}
			b, err = u.ask(r)
		default:
			b, err = u.recv()
		}
	}
	return nil, err
}

func a2sJoin(u *udp, b []byte) ([]byte, error) {
	parts := map[int][]byte{}
	for {
		r := &reader{b: b[4:]}
		id := r.i32()
		total, num := r.u8(), r.u8()
		if r.bad || id < 0 || total == 0 || total > 32 { // bit de poids fort : compressé (bzip2), abandonné depuis 2006
			return nil, errors.New("réponse découpée non prise en charge")
		}
		r.take(2)
		parts[num] = r.b
		if len(parts) == total {
			var out []byte
			for i := range total {
				out = append(out, parts[i]...)
			}
			if len(out) < 5 {
				return nil, errShort
			}
			return out, nil
		}
		for {
			var err error
			if b, err = u.recv(); err != nil {
				return nil, err
			}
			if len(b) > 12 && binary.LittleEndian.Uint32(b) == 0xfffffffe {
				break
			}
		}
	}
}

func A2S(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	b, err := a2sAsk(u, []byte("\xff\xff\xff\xffTSource Engine Query\x00"), 'I')
	if err != nil {
		return nil, err
	}
	r := &reader{b: b}
	r.u8()
	in := &Info{Name: r.str(), Map: r.str()}
	r.str()
	in.Mode = r.str()
	app := r.u16()
	in.Players, in.Max, in.Bots = r.u8(), r.u8(), r.u8()
	r.take(2)
	in.Password = r.u8() == 1
	if r.bad {
		return nil, errShort
	}
	// Le protocole compte les bots parmi les joueurs
	if in.Bots <= in.Players {
		in.Players -= in.Bots
	}
	if app == 2400 { // The Ship ajoute trois octets ici, sans effet sur la suite
		r.take(3)
	}
	if b, err = a2sAsk(u, []byte("\xff\xff\xff\xffU\xff\xff\xff\xff"), 'D'); err == nil {
		r = &reader{b: b}
		for n := r.u8(); n > 0 && !r.done(); n-- {
			r.u8()
			p := Player{Name: r.str(), Score: r.i32()}
			r.take(4)
			if !r.bad && p.Name != "" {
				in.List = append(in.List, p)
			}
		}
	}
	return in, nil
}

// ---- Quake III et Call of Duty

func Quake3(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	b, err := u.ask([]byte("\xff\xff\xff\xffgetstatus\n"))
	for err == nil && !bytes.HasPrefix(b, []byte("\xff\xff\xff\xffstatusResponse")) {
		b, err = u.recv()
	}
	if err != nil {
		return nil, err
	}
	lines := strings.Split(text(b[4:]), "\n")
	if len(lines) < 2 {
		return nil, errShort
	}
	kv := backslash(lines[1])
	in := &Info{Name: Uncolor(kv["sv_hostname"]), Map: kv["mapname"], Mode: kv["g_gametype"], Max: atoi(kv["sv_maxclients"]) - atoi(kv["sv_privateclients"]),
		Password: yes(kv["g_needpass"]) || yes(kv["pswrd"])}
	for _, l := range lines[2:] {
		f := strings.SplitN(l, " ", 3)
		if len(f) < 3 {
			continue
		}
		p := Player{Name: Uncolor(strings.Trim(f[2], "\"")), Score: atoi(f[0]), Bot: f[1] == "0"}
		in.List = append(in.List, p)
	}
	// Sur Call of Duty, un joueur du même PC a aussi un ping de 0 : pas de bots dans ces jeux
	if strings.HasPrefix(strings.ToLower(kv["gamename"]), "call of duty") {
		for i := range in.List {
			in.List[i].Bot = false
		}
	}
	countBots(in)
	return in, nil
}

func countBots(in *Info) {
	in.Players, in.Bots = 0, 0
	for _, p := range in.List {
		if p.Bot {
			in.Bots++
		} else {
			in.Players++
		}
	}
}

func backslash(s string) map[string]string {
	kv := map[string]string{}
	f := strings.Split(strings.TrimPrefix(s, "\\"), "\\")
	for i := 0; i+1 < len(f); i += 2 {
		kv[strings.ToLower(f[i])] = f[i+1]
	}
	return kv
}

// ---- GameSpy 1, 2 et 3

func common(in *Info, kv map[string]string) {
	in.Name, in.Map, in.Max = kv["hostname"], kv["mapname"], atoi(kv["maxplayers"])
	if in.Name == "" {
		in.Name = kv["servername"]
	}
	in.Mode = kv["gametype"]
	if in.Mode == "" {
		in.Mode = kv["gamemode"]
	}
	in.Password = yes(kv["password"])
	in.Players = len(in.List)
	if v, ok := kv["numplayers"]; ok {
		in.Players = atoi(v)
		if in.Players < len(in.List) {
			in.List = in.List[:max(0, in.Players)] // Battlefield 1942 garde les joueurs partis
		}
	}
}

func GameSpy1(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	b, err := u.ask([]byte(`\status\`))
	kv := map[string]string{}
	seen, last := map[string]bool{}, 0
	for err == nil {
		part := backslash(text(b))
		if len(part) == 0 {
			return nil, errShort
		}
		num := strconv.Itoa(len(seen) + 1)
		if _, n, ok := strings.Cut(part["queryid"], "."); ok {
			num = n
		}
		seen[num] = true
		if _, ok := part["final"]; ok || strings.HasSuffix(strings.TrimRight(string(b), "\x00"), `\final\`) {
			last = atoi(num)
		}
		for k, v := range part {
			kv[k] = v
		}
		if (last > 0 && len(seen) >= last) || len(seen) > 32 {
			break
		}
		b, err = u.recv()
	}
	if err != nil && kv["hostname"] == "" {
		return nil, err
	}
	in := &Info{}
	for i := range 128 {
		n := strconv.Itoa(i)
		name, ok := kv["playername_"+n]
		if !ok {
			if name, ok = kv["player_"+n]; !ok {
				continue
			}
		}
		score := kv["score_"+n]
		if score == "" {
			score = kv["frags_"+n]
		}
		in.List = append(in.List, Player{Name: name, Score: atoi(score)})
	}
	common(in, kv)
	return in, nil
}

func GameSpy2(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	ask := func(a, b, c byte) (*reader, error) {
		d, err := u.ask([]byte{0xfe, 0xfd, 0, 0, 0, 0, a | b<<1 | c<<2, a * 255, b * 255, c * 255})
		for err == nil && (len(d) < 5 || d[0] != 0 || d[4] != a|b<<1|c<<2) {
			d, err = u.recv()
		}
		if err != nil {
			return nil, err
		}
		return &reader{b: d[5:]}, nil
	}
	r, err := ask(1, 0, 0)
	if err != nil {
		return nil, err
	}
	kv := map[string]string{}
	for !r.done() {
		k := r.str()
		if k == "" {
			break
		}
		kv[strings.ToLower(k)] = r.str()
	}
	in := &Info{}
	if r, err = ask(0, 1, 0); err == nil {
		r.u8()
		if len(r.b) > 0 && r.b[0] <= 64 {
			r.u8()
		}
		var fields []string
		for !r.done() {
			f := r.str()
			if f == "" {
				break
			}
			fields = append(fields, strings.TrimSuffix(f, "_"))
		}
		for len(fields) > 0 && !r.done() {
			var p Player
			for i, f := range fields {
				v := r.str()
				if i == 0 && v == "" {
					r.b = nil
					break
				}
				switch f {
				case "player":
					p.Name = v
				case "score":
					p.Score = atoi(v)
				}
			}
			if p.Name != "" {
				in.List = append(in.List, p)
			}
		}
	}
	common(in, kv)
	return in, nil
}

func GameSpy3(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	b, err := u.ask([]byte{0xfe, 0xfd, 9, 0, 0, 0, 1})
	for err == nil && (len(b) < 6 || b[0] != 9) {
		b, err = u.recv()
	}
	if err != nil {
		return nil, err
	}
	req := []byte{0xfe, 0xfd, 0, 0, 0, 0, 1}
	r := &reader{b: b[5:]}
	if ch := atoi(r.str()); ch != 0 {
		req = binary.BigEndian.AppendUint32(req, uint32(int32(ch)))
	}
	b, err = u.ask(append(req, 0xff, 0xff, 0xff, 1))
	parts, total := map[int][]byte{}, 0
	for err == nil {
		if len(b) > 16 && b[0] == 0 && bytes.HasPrefix(b[5:], []byte("splitnum")) {
			id := int(b[14])
			if id&0x80 != 0 {
				id &= 0x7f
				total = id + 1
			}
			parts[id] = b[16:]
			if (total > 0 && len(parts) == total) || len(parts) > 32 {
				break
			}
		}
		b, err = u.recv()
	}
	if err != nil {
		return nil, err
	}
	kv := map[string]string{}
	var list []Player
	at := func(i int) *Player {
		for len(list) <= i {
			list = append(list, Player{})
		}
		return &list[i]
	}
	for i := range total {
		r = &reader{b: parts[i]}
		if i == 0 {
			for !r.done() {
				k := r.str()
				if k == "" {
					break
				}
				kv[strings.ToLower(k)] = r.str()
			}
		}
		for !r.done() {
			if r.b[0] <= 2 {
				r.u8()
				continue
			}
			field := r.str()
			for n := r.u8(); !r.done() && n < 256; n++ {
				v := r.str()
				if v == "" {
					break
				}
				switch field {
				case "player_":
					at(n).Name = v
				case "score_":
					at(n).Score = atoi(v)
				case "AIBot_":
					at(n).Bot = v == "1"
				}
			}
		}
	}
	in := &Info{}
	for _, p := range list {
		if p.Name != "" {
			in.List = append(in.List, p)
		}
	}
	common(in, kv)
	for _, p := range in.List {
		if p.Bot {
			in.Bots++
			in.Players--
		}
	}
	return in, nil
}

// ---- Unreal Tournament 2004, Killing Floor

func unrealString(r *reader) string {
	n := r.u8()
	var s string
	if n >= 0x80 {
		s = utf16le(r.take((n & 0x7f) * 2))
	} else {
		s = text(r.take(n))
	}
	var out strings.Builder
	skip := 0
	for _, c := range s {
		switch {
		case c == 0x1b:
			skip = 3 // code couleur
		case skip > 0:
			skip--
		case c >= 32:
			out.WriteRune(c)
		}
	}
	return out.String()
}

func Unreal2(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	ask := func(t byte) (*reader, error) {
		b, err := u.ask([]byte{0x79, 0, 0, 0, t})
		for err == nil && (len(b) < 5 || b[4] != t) {
			b, err = u.recv()
		}
		if err != nil {
			return nil, err
		}
		return &reader{b: b[5:]}, nil
	}
	r, err := ask(0)
	if err != nil {
		return nil, err
	}
	r.i32()
	unrealString(r)
	r.take(8)
	in := &Info{Name: unrealString(r), Map: unrealString(r), Mode: unrealString(r)}
	in.Players, in.Max = r.i32(), r.i32()
	if r.bad {
		return nil, errShort
	}
	if r, err = ask(1); err == nil {
		for !r.done() {
			if k, v := unrealString(r), unrealString(r); strings.EqualFold(k, "GamePassword") {
				in.Password = strings.EqualFold(v, "true")
			}
		}
	}
	if in.Players > 0 {
		if r, err = ask(2); err == nil {
			for !r.done() {
				id := r.i32()
				p := Player{Name: unrealString(r)}
				r.i32()
				p.Score = r.i32()
				r.i32()
				if !r.bad && id != 0 {
					in.List = append(in.List, p)
				}
			}
		}
	}
	return in, nil
}

// ---- All-Seeing Eye (Far Cry 2)

func ASE(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	b, err := u.ask([]byte("s"))
	if err != nil {
		return nil, err
	}
	if !bytes.HasPrefix(b, []byte("EYE1")) {
		return nil, errors.New("réponse inconnue")
	}
	r := &reader{b: b[4:]}
	s := func() string {
		n := r.u8() - 1
		if n < 0 {
			return ""
		}
		return text(r.take(n))
	}
	s()
	s()
	in := &Info{Name: s(), Mode: s(), Map: s()}
	s()
	in.Password = s() == "1"
	in.Players, in.Max = atoi(s()), atoi(s())
	if r.bad {
		return nil, errShort
	}
	for !r.done() && s() != "" {
		s()
	}
	for !r.done() {
		f := r.u8()
		var p Player
		for bit := 1; bit <= 32; bit <<= 1 {
			if f&bit == 0 {
				continue
			}
			v := s()
			if bit == 1 {
				p.Name = v
			} else if bit == 8 {
				p.Score = atoi(v)
			}
		}
		if p.Name != "" {
			in.List = append(in.List, p)
		}
	}
	return in, nil
}

// ---- Teeworlds 0.7

func Teeworlds(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	mine := rnd()
	req := binary.BigEndian.AppendUint32([]byte{1 << 2, 0, 0, 0xff, 0xff, 0xff, 0xff, 5}, mine)
	b, err := u.ask(append(req, make([]byte, 508)...))
	for err == nil && !(len(b) >= 12 && b[0]>>2 == 1 && b[7] == 5 && binary.BigEndian.Uint32(b[3:]) == mine) {
		b, err = u.recv()
	}
	if err != nil {
		return nil, err
	}
	req = append([]byte{8<<2 | 1}, b[8:12]...)
	req = binary.BigEndian.AppendUint32(req, mine)
	b, err = u.ask(append(req, "\xff\xff\xff\xffgie3\x01"...))
	for err == nil && !(len(b) > 17 && string(b[9:17]) == "\xff\xff\xff\xffinf3") {
		b, err = u.recv()
	}
	if err != nil {
		return nil, err
	}
	r := &reader{b: b[17:]}
	num := func() int { // entier compressé de Teeworlds
		c := r.u8()
		neg, v, sh := c&0x40 != 0, c&0x3f, 6
		for c&0x80 != 0 && sh < 32 {
			c = r.u8()
			v |= (c & 0x7f) << sh
			sh += 7
		}
		if neg {
			return ^v
		}
		return v
	}
	num()
	r.str()
	in := &Info{Name: r.str()}
	r.str()
	in.Map, in.Mode = r.str(), r.str()
	in.Password = num()&1 != 0
	num()
	num()
	num()
	clients := num()
	in.Max = num()
	if r.bad {
		return nil, errShort
	}
	for range clients {
		p := Player{Name: r.str()}
		r.str()
		num()
		p.Score = num()
		p.Bot = num()&2 != 0
		if r.bad {
			break
		}
		in.List = append(in.List, p)
	}
	countBots(in)
	return in, nil
}

// ---- SuperTuxKart (découverte sur le réseau local)

func SuperTuxKart(ctx context.Context, addr string, _ Options) (*Info, error) {
	u, err := dialUDP(ctx, addr)
	if err != nil {
		return nil, err
	}
	defer u.close()
	b, err := u.ask([]byte("\x0astk-server"))
	if err != nil {
		return nil, err
	}
	r := &reader{b: b}
	r.take(4)
	in := &Info{Name: text(r.take(r.u8()))}
	in.Max, in.Players = r.u8(), r.u8()
	r.b16()
	r.u8()
	in.Mode = map[int]string{0: "Grand prix", 1: "Grand prix contre la montre", 3: "Course", 4: "Contre la montre", 6: "Football", 7: "Mêlée générale", 8: "Capture du drapeau"}[r.u8()]
	in.Password = r.u8() == 1
	r.u8()
	if r.bad {
		return nil, errShort
	}
	in.Map = text(r.take(r.u8()))
	return in, nil
}
