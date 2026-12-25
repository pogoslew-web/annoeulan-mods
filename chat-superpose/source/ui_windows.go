package main

// Fenêtre du chat superposé.
//   Mode « fantôme » (par défaut) : seules des bulles flottent au-dessus du jeu, la souris et le clavier passent
//   à travers, la fenêtre ne prend jamais le focus ; les bulles s'effacent toutes seules.
//   Mode « écriture » (Ctrl+Entrée) : panneau avec l'historique du salon et une zone de saisie ;
//   Entrée envoie, Échap (ou Ctrl+Entrée) rend la main au jeu.

import (
	"errors"
	"math"
	"net"
	"strings"
	"syscall"
	"time"
	"unsafe"
)

const (
	className        = "AnnoeuLANChatSuperpose"
	wmAppUpdate      = wmApp + 1 // la boucle réseau a du nouveau
	wmAppTray        = wmApp + 2 // clic sur l'icône près de l'horloge
	wmAppShow        = wmApp + 3 // un deuxième lancement demande d'ouvrir le chat
	wmAppSent        = wmApp + 4 // fin d'un envoi
	timerAnim        = 1
	hotkeyID         = 1
	enChange         = 0x0300
	keyR, keyG, keyB = 255, 0, 255 // couleur rendue transparente (jamais utilisée ailleurs)
)

type item struct {
	t   Toast
	h   int32 // hauteur mesurée
	txt string
	hdr string
}

type App struct {
	cfg     Config
	cfgPath string
	exe     string
	model   *Model
	client  *Client
	wake    chan struct{}

	hwnd, edit uintptr
	trayWnd    uintptr // fenêtre invisible : icône près de l'horloge et menu
	inst       uintptr
	active     bool
	prevFg     uintptr
	scale      float64
	alpha      float64 // opacité actuelle (0..1) du mode fantôme
	shown      bool
	items      []item // bulles affichées (mode fantôme)
	scroll     int32  // défilement de l'historique (pixels depuis le bas)
	lastVer    int
	hotkeyOK   bool
	uiErr      string
	uiErrUntil time.Time
	prompt     int // 0 : message ; 1 : pseudo ; 2 : code secret
	promptName string
	sending    bool
	failedText string
	welcome    bool

	fText, fName, fSmall, fHead uintptr
	brEdit                      uintptr
	icoNormal, icoUnread        uintptr
	trayUnread                  bool
	taskbarMsg                  uint32
	headerChan                  rect
}

var app *App

func (a *App) s(x float64) int32 { return int32(math.Round(x * a.scale)) }

func (a *App) widthPx() int32 { return a.s([]float64{320, 390, 480}[a.cfg.Size]) }

func (a *App) basePx() float64 { return []float64{13, 14.5, 16.5}[a.cfg.Size] }

// ---------- création ----------

func (a *App) createWindow() error {
	a.inst, _, _ = pGetModuleHandle.Call(0)
	cursor, _, _ := pLoadCursor.Call(0, idcArrow)
	appIcon, _, _ := pLoadIcon.Call(a.inst, uintptr(unsafe.Pointer(u16("APP"))))
	wc := wndClassEx{
		WndProc:   syscall.NewCallback(wndProc),
		Instance:  a.inst,
		Cursor:    cursor,
		Icon:      appIcon,
		IconSm:    appIcon,
		ClassName: u16(className),
	}
	wc.Size = uint32(unsafe.Sizeof(wc))
	if r, _, err := pRegisterClassEx.Call(ptr(&wc)); r == 0 {
		return err
	}
	ex := uintptr(wsExLayered | wsExTopmost | wsExToolWindow | wsExTransparent | wsExNoActivate)
	h, _, err := pCreateWindowEx.Call(ex, uintptr(unsafe.Pointer(u16(className))), uintptr(unsafe.Pointer(u16("Chat de la LAN"))),
		wsPopup|wsClipChildren, 0, 0, 300, 300, 0, 0, a.inst, 0)
	if h == 0 {
		return err
	}
	a.hwnd = h
	tw, _, _ := pCreateWindowEx.Call(0, uintptr(unsafe.Pointer(u16(className))), uintptr(unsafe.Pointer(u16("Chat de la LAN (icône)"))), wsPopup, 0, 0, 0, 0, 0, 0, a.inst, 0)
	a.trayWnd = tw
	a.updateDPI()
	ed, _, err := pCreateWindowEx.Call(0, uintptr(unsafe.Pointer(u16("EDIT"))), 0, wsChild|esAutoHScroll, 0, 0, 100, 20, h, 2, a.inst, 0)
	if ed == 0 {
		return err
	}
	a.edit = ed
	pSendMessage.Call(ed, emSetLimitText, 500, 0)
	a.brEdit, _, _ = pCreateSolidBrush.Call(rgb(28, 34, 50))
	a.makeFonts()
	a.taskbarMsg = registerMsg("TaskbarCreated")
	a.hotkeyOK = registerHotkey(h)
	a.icoNormal, a.icoUnread = makeIcon(a.s(16), false), makeIcon(a.s(16), true)
	a.addTray()
	a.layout()
	return nil
}

func registerMsg(name string) uint32 {
	r, _, _ := pRegisterWindowMessage.Call(uintptr(unsafe.Pointer(u16(name))))
	return uint32(r)
}

func registerHotkey(h uintptr) bool {
	r, _, _ := pRegisterHotKey.Call(h, hotkeyID, modControl|modNoRepeat, vkReturn)
	return r != 0
}

func (a *App) updateDPI() {
	dpi := uintptr(96)
	if pGetDpiForWindow.Find() == nil {
		if d, _, _ := pGetDpiForWindow.Call(a.hwnd); d != 0 {
			dpi = d
		}
	}
	a.scale = float64(dpi) / 96
}

func (a *App) makeFonts() {
	for _, f := range []uintptr{a.fText, a.fName, a.fSmall, a.fHead} {
		if f != 0 {
			pDeleteObject.Call(f)
		}
	}
	b := a.basePx()
	mk := func(px float64, weight int) uintptr {
		f, _, _ := pCreateFont.Call(uintptr(-a.s(px)), 0, 0, 0, uintptr(weight), 0, 0, 0, 1, 0, 0, 5, 0, uintptr(unsafe.Pointer(u16("Segoe UI"))))
		return f
	}
	a.fText = mk(b, 400)
	a.fName = mk(b*0.92, 700)
	a.fSmall = mk(b*0.8, 400)
	a.fHead = mk(b*1.02, 700)
	if a.edit != 0 {
		pSendMessage.Call(a.edit, wmSetFont, a.fText, 1)
		m := uintptr(a.s(8))
		pSendMessage.Call(a.edit, emSetMargins, ecLeftMargin|ecRightMargin, m|m<<16)
	}
}

// ---------- position ----------

var (
	monPrimary, monOthers []rect
	enumCB                = syscall.NewCallback(func(hmon, hdc, lprc, lparam uintptr) uintptr {
		mi := monitorInfo{}
		mi.Size = uint32(unsafe.Sizeof(mi))
		pGetMonitorInfo.Call(hmon, ptr(&mi))
		if mi.Flags&1 != 0 {
			monPrimary = append(monPrimary, mi.Work)
		} else {
			monOthers = append(monOthers, mi.Work)
		}
		return 1
	})
)

// monitors : zones utiles des écrans (sans la barre des tâches), l'écran principal d'abord.
// Appelée uniquement depuis la fenêtre (un seul fil) ; le rappel est créé une seule fois.
func monitors() []rect {
	monPrimary, monOthers = nil, nil
	pEnumDisplayMonitors.Call(0, 0, enumCB, 0)
	return append(append([]rect(nil), monPrimary...), monOthers...)
}

func (a *App) screenRect() rect {
	ms := monitors()
	if len(ms) == 0 {
		return rect{0, 0, 1280, 720}
	}
	if a.cfg.Screen < len(ms) {
		return ms[a.cfg.Screen]
	}
	return ms[0]
}

// layout place la fenêtre dans le coin choisi ; en mode écriture, elle devient un panneau.
func (a *App) layout() {
	wk := a.screenRect()
	w := a.widthPx()
	sh := wk.B - wk.T
	var h int32
	if a.active {
		w += a.s(30)
		h = min32(a.s(560), sh*62/100)
	} else {
		h = sh * 60 / 100
	}
	m := a.s(14)
	x, y := wk.L+m, wk.T+m
	if strings.HasSuffix(a.cfg.Corner, "droit") {
		x = wk.R - m - w
	}
	if strings.HasPrefix(a.cfg.Corner, "bas") {
		y = wk.B - m - h
	}
	pSetWindowPos.Call(a.hwnd, ^uintptr(0), uintptr(x), uintptr(y), uintptr(w), uintptr(h), swpNoActivate)
	if a.active {
		field := h - a.s(14) - a.s(18) - a.s(34) // haut du cadre de saisie (voir paintPanel)
		eh := a.s(a.basePx() * 1.5)
		pMoveWindow.Call(a.edit, uintptr(a.s(16)), uintptr(field+(a.s(34)-eh)/2), uintptr(w-a.s(32)), uintptr(eh), 1)
	}
}

func min32(a, b int32) int32 {
	if a < b {
		return a
	}
	return b
}

// ---------- modes ----------

func (a *App) setExStyle(ghost bool) {
	ex := uintptr(wsExLayered | wsExTopmost | wsExToolWindow)
	if ghost {
		ex |= wsExTransparent | wsExNoActivate
	}
	idx := int32(gwlExStyle)
	pSetWindowLongPtr.Call(a.hwnd, uintptr(idx), ex)
	pSetWindowPos.Call(a.hwnd, ^uintptr(0), 0, 0, 0, 0, swpNoMove|swpNoSize|swpNoActivate|swpFrameChanged)
}

func (a *App) setAlpha(f float64) {
	al := uintptr(math.Round(f * float64(a.cfg.Opacity) / 100 * 255))
	pSetLayeredWindowAttributes.Call(a.hwnd, rgb(keyR, keyG, keyB), al, lwaColorKey|lwaAlpha)
}

func (a *App) activate() {
	if a.active {
		pSetForegroundWindow.Call(a.hwnd)
		pSetFocus.Call(a.edit)
		return
	}
	fg, _, _ := pGetForegroundWindow.Call()
	if fg != a.hwnd {
		a.prevFg = fg
	}
	a.active = true
	activeFlag.Store(true)
	a.scroll = 0
	a.model.mu.Lock()
	a.model.Unread = 0
	a.model.Toasts = nil // tout est visible dans le panneau : pas de bulles en double ensuite
	needPseudo := a.model.Ready && a.model.Me.Name == ""
	a.model.mu.Unlock()
	if needPseudo && a.prompt == 0 {
		a.setPrompt(1)
	}
	a.updateTray()
	a.setExStyle(false)
	a.layout()
	a.setAlpha(1)
	pShowWindow.Call(a.edit, swShow)
	pShowWindow.Call(a.hwnd, swShow)
	pBringWindowToTop.Call(a.hwnd)
	pSetForegroundWindow.Call(a.hwnd)
	pSetFocus.Call(a.edit)
	a.shown = true
	pKillTimer.Call(a.hwnd, timerAnim)
	pInvalidateRect.Call(a.hwnd, 0, 0)
	a.poke()
}

func (a *App) deactivate(giveBack bool) {
	if !a.active {
		return
	}
	a.active = false
	activeFlag.Store(false)
	pShowWindow.Call(a.edit, swHide)
	a.setExStyle(true)
	a.layout()
	if giveBack && a.prevFg != 0 {
		if ok, _, _ := pIsWindow.Call(a.prevFg); ok != 0 {
			pSetForegroundWindow.Call(a.prevFg)
		}
	}
	a.alpha = 1
	a.items = nil
	a.refreshGhost(true)
	if len(a.items) == 0 { // rien à afficher : la fenêtre disparaît tout de suite (pas d'anciennes bulles)
		pShowWindow.Call(a.hwnd, swHide)
		a.shown = false
		pKillTimer.Call(a.hwnd, timerAnim)
	}
}

func (a *App) toggle() {
	if a.active {
		a.deactivate(true)
	} else {
		a.activate()
	}
}

// refreshGhost recalcule les bulles du mode fantôme et lance l'animation d'apparition / disparition.
func (a *App) refreshGhost(force bool) {
	if a.active {
		return
	}
	now := time.Now()
	a.model.mu.Lock()
	a.model.prune(now)
	var list []Toast
	if a.cfg.Always {
		list = a.model.lastMessages(5)
		for _, t := range a.model.Toasts {
			if t.Channel != "" {
				list = append(list, t)
			}
		}
	} else {
		list = append(list, a.model.Toasts...)
	}
	if a.welcome {
		list = append(list, Toast{Msg: Message{Name: "Chat de la LAN", Text: welcomeText(a.hotkeyOK)}, Kind: KindOrg})
	}
	ver := a.model.Version
	a.model.mu.Unlock()
	if len(list) > 6 {
		list = list[len(list)-6:]
	}
	if len(list) > 0 {
		if force || ver != a.lastVer || len(list) != len(a.items) {
			a.measure(list)
			pInvalidateRect.Call(a.hwnd, 0, 0)
		}
		if !a.shown {
			a.alpha = 0
			a.setAlpha(0)
			pSetWindowPos.Call(a.hwnd, ^uintptr(0), 0, 0, 0, 0, swpNoMove|swpNoSize|swpNoActivate|swpShowWindow)
			a.shown = true
		}
	}
	a.lastVer = ver
	if a.shown {
		pSetTimer.Call(a.hwnd, timerAnim, 40, 0)
	}
}

func welcomeText(hk bool) string {
	if hk {
		return "Prêt ! Ctrl+Entrée pour écrire, Échap pour revenir au jeu. Réglages : clic droit sur l'icône près de l'horloge."
	}
	return "Prêt ! Ctrl+Entrée est déjà pris par un autre programme : clique sur l'icône près de l'horloge pour écrire."
}

// tick : animation du mode fantôme (fondu), expiration des bulles.
func (a *App) tick() {
	if a.active {
		pKillTimer.Call(a.hwnd, timerAnim)
		return
	}
	now := time.Now()
	a.model.mu.Lock()
	changed := a.model.prune(now)
	a.model.mu.Unlock()
	if changed {
		a.refreshGhost(false)
	}
	target := 0.0
	if len(a.items) > 0 && (a.hasLive() || a.cfg.Always || a.welcome) {
		target = 1
	}
	if a.alpha < target {
		a.alpha = math.Min(target, a.alpha+0.2)
	} else if a.alpha > target {
		a.alpha = math.Max(target, a.alpha-0.08)
	}
	a.setAlpha(a.alpha)
	if a.alpha == 0 && target == 0 {
		pShowWindow.Call(a.hwnd, swHide)
		a.shown = false
		a.items = nil
		pKillTimer.Call(a.hwnd, timerAnim)
	}
}

func (a *App) hasLive() bool {
	a.model.mu.Lock()
	defer a.model.mu.Unlock()
	return len(a.model.Toasts) > 0
}

// ---------- mesure et dessin ----------

func (a *App) withDC(fn func(dc uintptr)) {
	dc, _, _ := pCreateCompatibleDC.Call(0)
	defer pDeleteDC.Call(dc)
	fn(dc)
}

func (a *App) textHeight(dc, font uintptr, s string, w int32) int32 {
	pSelectObject.Call(dc, font)
	r := rect{0, 0, w, 0}
	pDrawText.Call(dc, uintptr(unsafe.Pointer(u16(s))), ^uintptr(0), ptr(&r), dtWordBreak|dtCalcRect|dtNoPrefix|dtEditControl)
	return r.B - r.T
}

func toastHeader(t Toast) string {
	n := t.Msg.Name
	if t.Kind == KindOrg && t.Msg.Org {
		n = "📢 " + n
	}
	if t.Channel != "" {
		n += "  ·  # " + t.Channel
	}
	return n
}

func (a *App) measure(list []Toast) {
	w := a.widthPx() - 2*a.s(12)
	a.items = a.items[:0]
	a.withDC(func(dc uintptr) {
		for _, t := range list {
			it := item{t: t, txt: displayText(t.Msg), hdr: toastHeader(t)}
			it.h = a.s(8) + a.lineHeight(dc, a.fName) + a.s(2) + a.textHeight(dc, a.fText, it.txt, w) + a.s(9)
			a.items = append(a.items, it)
		}
	})
}

func hsl(h int, s, l float64) (uint8, uint8, uint8) {
	c := (1 - math.Abs(2*l-1)) * s
	hp := float64(h) / 60
	x := c * (1 - math.Abs(math.Mod(hp, 2)-1))
	var r, g, b float64
	switch {
	case hp < 1:
		r, g = c, x
	case hp < 2:
		r, g = x, c
	case hp < 3:
		g, b = c, x
	case hp < 4:
		g, b = x, c
	case hp < 5:
		r, b = x, c
	default:
		r, b = c, x
	}
	m := l - c/2
	return uint8((r + m) * 255), uint8((g + m) * 255), uint8((b + m) * 255)
}

func nameColor(name string) uintptr {
	r, g, b := hsl(hue(name), 0.7, 0.7)
	return rgb(r, g, b)
}

func fillRect(dc uintptr, r rect, col uintptr) {
	br, _, _ := pCreateSolidBrush.Call(col)
	pFillRect.Call(dc, ptr(&r), br)
	pDeleteObject.Call(br)
}

func roundRect(dc uintptr, r rect, rad int32, fill, border uintptr) {
	br, _, _ := pCreateSolidBrush.Call(fill)
	pen, _, _ := pCreatePen.Call(0, 1, border)
	ob, _, _ := pSelectObject.Call(dc, br)
	op, _, _ := pSelectObject.Call(dc, pen)
	pRoundRect.Call(dc, uintptr(r.L), uintptr(r.T), uintptr(r.R), uintptr(r.B), uintptr(rad), uintptr(rad))
	pSelectObject.Call(dc, ob)
	pSelectObject.Call(dc, op)
	pDeleteObject.Call(br)
	pDeleteObject.Call(pen)
}

func drawText(dc, font uintptr, s string, r rect, col uintptr, flags uintptr) {
	pSelectObject.Call(dc, font)
	pSetTextColor.Call(dc, col)
	pDrawText.Call(dc, uintptr(unsafe.Pointer(u16(s))), ^uintptr(0), ptr(&r), flags|dtNoPrefix)
}

var (
	colBubble = rgb(17, 21, 31)
	colPanel  = rgb(14, 18, 27)
	colLine   = rgb(44, 52, 72)
	colText   = rgb(232, 235, 241)
	colMuted  = rgb(139, 147, 165)
	colAccent = rgb(122, 162, 255)
	colGold   = rgb(251, 191, 36)
	colRed    = rgb(248, 113, 113)
	colGreen  = rgb(52, 211, 153)
	colKey    = rgb(keyR, keyG, keyB)
)

func (a *App) paint() {
	var ps paintStruct
	hdc, _, _ := pBeginPaint.Call(a.hwnd, ptr(&ps))
	defer pEndPaint.Call(a.hwnd, ptr(&ps))
	var cr rect
	pGetClientRect.Call(a.hwnd, ptr(&cr))
	W, H := cr.R, cr.B
	mem, _, _ := pCreateCompatibleDC.Call(hdc)
	bmp, _, _ := pCreateCompatibleBitmap.Call(hdc, uintptr(W), uintptr(H))
	old, _, _ := pSelectObject.Call(mem, bmp)
	pSetBkMode.Call(mem, bkTransparent)
	fillRect(mem, cr, colKey)
	if a.active {
		a.paintPanel(mem, W, H)
	} else {
		a.paintGhost(mem, W, H)
	}
	pBitBlt.Call(hdc, 0, 0, uintptr(W), uintptr(H), mem, 0, 0, 0x00CC0020)
	pSelectObject.Call(mem, old)
	pDeleteObject.Call(bmp)
	pDeleteDC.Call(mem)
}

func (a *App) paintGhost(dc uintptr, W, H int32) {
	gap := a.s(6)
	total := int32(0)
	start := 0
	for i := len(a.items) - 1; i >= 0; i-- {
		if total+a.items[i].h > H {
			start = i + 1
			break
		}
		total += a.items[i].h + gap
	}
	y := int32(0)
	if strings.HasPrefix(a.cfg.Corner, "bas") {
		y = H - total + gap
	}
	pad := a.s(12)
	for _, it := range a.items[start:] {
		border := colLine
		switch it.t.Kind {
		case KindMention:
			border = colAccent
		case KindOrg:
			border = colGold
		}
		r := rect{0, y, W, y + it.h}
		roundRect(dc, r, a.s(14), colBubble, border)
		if it.t.Kind != KindNormal {
			fillRect(dc, rect{1, y + a.s(8), a.s(4), y + it.h - a.s(8)}, border)
		}
		nc := nameColor(it.t.Msg.Name)
		if it.t.Kind == KindOrg {
			nc = colGold
		}
		inner := rect{pad, y + a.s(8), W - pad, y + it.h}
		drawText(dc, a.fName, it.hdr, inner, nc, dtSingleLine|dtEndEllipsis)
		inner.T += a.lineHeight(dc, a.fName) + a.s(2)
		drawText(dc, a.fText, it.txt, inner, colText, dtWordBreak|dtEditControl)
		y += it.h + gap
	}
}

func (a *App) lineHeight(dc, font uintptr) int32 {
	pSelectObject.Call(dc, font)
	r := rect{}
	pDrawText.Call(dc, uintptr(unsafe.Pointer(u16("Ag"))), ^uintptr(0), ptr(&r), dtCalcRect|dtSingleLine|dtNoPrefix)
	return r.B - r.T
}

func clock(at int64) string {
	t := time.Unix(at, 0)
	return twoDigits(t.Hour()) + ":" + twoDigits(t.Minute())
}

func twoDigits(n int) string {
	if n < 10 {
		return "0" + itoa(n)
	}
	return itoa(n)
}

// paintPanel : mode écriture (historique, salon, saisie).
func (a *App) paintPanel(dc uintptr, W, H int32) {
	roundRect(dc, rect{0, 0, W, H}, a.s(16), colPanel, colLine)
	pad := a.s(14)
	a.model.mu.Lock()
	chName := a.model.channelName(a.model.Channel)
	online := len(a.model.Online)
	hist := append([]Message(nil), a.model.History...)
	typing := append([]string(nil), a.model.Typing...)
	status := a.model.Status
	me := a.model.Me
	on := a.model.On
	ready := a.model.Ready
	nchan := len(a.model.Channels)
	a.model.mu.Unlock()

	// en-tête : salon (clic ou Tab pour changer) et joueurs en ligne
	headH := a.s(44)
	title := "# " + chName
	if nchan > 1 {
		title += "  ▾"
	}
	drawText(dc, a.fHead, title, rect{pad, 0, W - a.s(120), headH}, colText, dtSingleLine|dtVCenter|dtEndEllipsis)
	a.headerChan = rect{0, 0, W - a.s(120), headH}
	drawText(dc, a.fSmall, "● "+itoa(online)+" en ligne", rect{W - a.s(130), 0, W - pad, headH}, colGreen, dtSingleLine|dtVCenter|dtRight)
	fillRect(dc, rect{a.s(1), headH, W - a.s(1), headH + 1}, colLine)

	// bas : ligne d'état, saisie, aide
	editTop := H - a.s(14) - a.s(18) - a.s(34)
	roundRect(dc, rect{pad - a.s(2), editTop - a.s(2), W - pad + a.s(2), editTop + a.s(36)}, a.s(10), rgb(28, 34, 50), colAccent)
	help := "Entrée : envoyer  ·  Échap : revenir au jeu  ·  Tab : salon"
	if a.prompt > 0 {
		help = "Entrée : valider  ·  Échap : revenir au jeu"
	}
	drawText(dc, a.fSmall, help, rect{pad, H - a.s(14) - a.s(16), W - pad, H - a.s(6)}, colMuted, dtSingleLine|dtEndEllipsis)
	stateTop := editTop - a.s(24)
	line, lineCol := "", colMuted
	switch {
	case a.uiErr != "" && time.Now().Before(a.uiErrUntil):
		line, lineCol = a.uiErr, colRed
	case status != "":
		line, lineCol = status, colRed
	case me.Banned > 0:
		line, lineCol = "Exclu par l'organisation jusqu'à "+clock(me.Banned)+orReason(me.Reason), colRed
	case me.Muted > 0:
		line, lineCol = "En sourdine jusqu'à "+clock(me.Muted)+orReason(me.Reason), colGold
	case !on:
		line, lineCol = "Le chat est fermé par l'organisation.", colGold
	case len(typing) == 1:
		line = typing[0] + " écrit…"
	case len(typing) > 1:
		line = strings.Join(typing, ", ") + " écrivent…"
	case a.sending:
		line = "Envoi…"
	}
	if line != "" {
		drawText(dc, a.fSmall, line, rect{pad, stateTop, W - pad, editTop - a.s(4)}, lineCol, dtSingleLine|dtVCenter|dtEndEllipsis)
	}

	// historique (du plus récent, en bas, vers le haut)
	top, bottom := headH+a.s(6), stateTop
	rgn, _, _ := pCreateRectRgn.Call(0, uintptr(top), uintptr(W), uintptr(bottom))
	pSelectClipRgn.Call(dc, rgn)
	defer func() { pSelectClipRgn.Call(dc, 0); pDeleteObject.Call(rgn) }()
	tw := W - 2*pad - a.s(6)
	if a.prompt > 0 || !ready || a.client.Base() == "" {
		msg := a.promptText(ready)
		drawText(dc, a.fText, msg, rect{pad, top + a.s(10), W - pad, bottom}, colText, dtWordBreak|dtEditControl)
		return
	}
	if len(hist) == 0 {
		drawText(dc, a.fText, "Aucun message pour l'instant. Écris le premier !", rect{pad, top + a.s(10), W - pad, bottom}, colMuted, dtWordBreak)
		return
	}
	y := bottom + a.scroll
	i := len(hist) - 1
	defer func() {
		// tout l'historique tient (ou on est remonté au premier message) : pas de vide au-dessus
		if i < 0 && y > top+a.s(10) && a.scroll > 0 {
			a.scroll = max(0, a.scroll-(y-top-a.s(10)))
			pInvalidateRect.Call(a.hwnd, 0, 0)
		}
	}()
	for ; i >= 0 && y > top; i-- {
		m := hist[i]
		txt := displayText(m)
		hdrH := a.lineHeight(dc, a.fName)
		txtH := a.textHeight(dc, a.fText, txt, tw)
		if m.Sys {
			hdrH = 0
		}
		h := hdrH + txtH + a.s(10)
		y -= h
		if y > bottom {
			continue
		}
		x := pad + a.s(6)
		if !m.Mine && !m.Sys && mentions(m.Text, me.Name) {
			fillRect(dc, rect{pad - a.s(4), y + a.s(2), pad - a.s(1), y + h - a.s(8)}, colAccent)
		}
		if m.Org {
			fillRect(dc, rect{pad - a.s(4), y + a.s(2), pad - a.s(1), y + h - a.s(8)}, colGold)
		}
		if m.Sys {
			drawText(dc, a.fSmall, txt, rect{x, y, W - pad, y + h}, colMuted, dtWordBreak|dtEditControl)
			continue
		}
		nc := nameColor(m.Name)
		name := m.Name
		if m.Org {
			nc, name = colGold, "📢 "+m.Name
		}
		if m.Mine {
			nc = colAccent
		}
		drawText(dc, a.fName, name, rect{x, y, W - pad, y + hdrH}, nc, dtSingleLine|dtEndEllipsis)
		pSelectObject.Call(dc, a.fName)
		nw := textWidth(dc, name)
		drawText(dc, a.fSmall, clock(m.At), rect{x + nw + a.s(8), y, W - pad, y + hdrH}, colMuted, dtSingleLine|dtVCenter)
		drawText(dc, a.fText, txt, rect{x, y + hdrH, W - pad, y + hdrH + txtH}, colText, dtWordBreak|dtEditControl)
	}
}

func orReason(r string) string {
	if r == "" {
		return "."
	}
	return " (" + r + ")."
}

func textWidth(dc uintptr, s string) int32 {
	r := rect{}
	pDrawText.Call(dc, uintptr(unsafe.Pointer(u16(s))), ^uintptr(0), ptr(&r), dtCalcRect|dtSingleLine|dtNoPrefix)
	return r.R - r.L
}

func (a *App) promptText(ready bool) string {
	switch {
	case a.client.Base() == "":
		return "Adresse du site de la LAN inconnue.\n\nTélécharge le chat depuis le site de la LAN, sur ce PC : bouton « Chat par-dessus le jeu » dans le chat du site."
	case !ready:
		return "Connexion au site de la LAN…"
	case a.prompt == 1:
		return "Ce programme ne connaît pas encore ton pseudo.\n\nLe plus simple : télécharge le chat depuis le site de la LAN, sur ce PC, avec le navigateur où tu as ton pseudo.\n\nSinon, tape ton pseudo ci-dessous (puis ton code secret) : il sera repris ici, et le navigateur devra le récupérer à son tour."
	case a.prompt == 2:
		return "Code secret de « " + a.promptName + " » :\n\n(nouveau pseudo : choisis un code d'au moins 4 caractères et retiens-le)"
	}
	return ""
}

func (a *App) setPrompt(p int) {
	a.prompt = p
	pSetWindowText.Call(a.edit, uintptr(unsafe.Pointer(u16(""))))
	ch := uintptr(0)
	cue := "Écris ton message…"
	switch p {
	case 1:
		cue = "Ton pseudo"
	case 2:
		ch, cue = '•', "Ton code secret"
	}
	pSendMessage.Call(a.edit, emSetPasswordChar, ch, 0)
	pSendMessage.Call(a.edit, emSetCueBanner, 1, uintptr(unsafe.Pointer(u16(cue))))
	pInvalidateRect.Call(a.edit, 0, 1)
	pInvalidateRect.Call(a.hwnd, 0, 0)
}

func (a *App) showError(msg string) {
	a.uiErr, a.uiErrUntil = msg, time.Now().Add(8*time.Second)
	pInvalidateRect.Call(a.hwnd, 0, 0)
	go func() { time.Sleep(8100 * time.Millisecond); pInvalidateRect.Call(a.hwnd, 0, 0) }()
}

func friendly(err error) string {
	var se ErrServer
	if errors.As(err, &se) {
		return se.Msg
	}
	var ne net.Error
	if errors.As(err, &ne) || strings.Contains(err.Error(), "connect") {
		return "Site de la LAN injoignable : vérifie le câble réseau."
	}
	return "Erreur : " + err.Error()
}

// submit : Entrée dans la zone de saisie.
func (a *App) submit() {
	text := strings.TrimSpace(getWindowText(a.edit))
	if text == "" || a.sending {
		return
	}
	switch a.prompt {
	case 1:
		a.promptName = text
		a.setPrompt(2)
		return
	case 2:
		name, code := a.promptName, text
		a.setPrompt(2)
		a.sending = true
		go func() {
			_, err := a.client.Claim(name, code)
			msg := ""
			if err != nil {
				msg = friendly(err)
			}
			a.postResult(msg, "")
		}()
		return
	}
	a.model.mu.Lock()
	ch := a.model.Channel
	a.model.mu.Unlock()
	pSetWindowText.Call(a.edit, uintptr(unsafe.Pointer(u16(""))))
	a.sending = true
	a.scroll = 0
	pInvalidateRect.Call(a.hwnd, 0, 0)
	go func() {
		st, err := a.client.Send(ch, text)
		msg := ""
		if err != nil {
			msg = friendly(err)
		}
		if st != nil && st.API == "annoeulan-chat" {
			a.model.mu.Lock()
			a.model.applyState(st, time.Now(), true)
			a.model.mu.Unlock()
		}
		failed := ""
		if err != nil {
			failed = text
		}
		a.postResult(msg, failed)
	}()
}

var results = make(chan [2]string, 4)

func (a *App) postResult(msg, failed string) {
	results <- [2]string{msg, failed}
	pPostMessage.Call(a.hwnd, wmAppSent, 0, 0)
}

func (a *App) onSent() {
	for {
		select {
		case r := <-results:
			a.sending = false
			if a.prompt == 2 {
				if r[0] != "" {
					a.showError(r[0])
					a.setPrompt(1)
				} else {
					a.setPrompt(0)
					a.poke()
				}
				continue
			}
			if r[0] != "" {
				a.showError(r[0])
				if r[1] != "" && getWindowText(a.edit) == "" {
					pSetWindowText.Call(a.edit, uintptr(unsafe.Pointer(u16(r[1]))))
				}
			}
			a.poke()
			pInvalidateRect.Call(a.hwnd, 0, 0)
		default:
			return
		}
	}
}

func (a *App) cycleChannel() {
	a.model.mu.Lock()
	next := a.model.nextChannel()
	a.model.setChannel(next)
	a.model.mu.Unlock()
	a.cfg.Channel = next
	a.save()
	a.scroll = 0
	pInvalidateRect.Call(a.hwnd, 0, 0)
	a.poke()
}

func (a *App) save() { _ = saveConfig(a.cfgPath, a.cfg); a.syncFlags() }

func (a *App) poke() {
	select {
	case a.wake <- struct{}{}:
	default:
	}
}

// ---------- boucle des messages Windows ----------

func wndProc(h, msg, wp, lp uintptr) uintptr {
	a := app
	switch uint32(msg) {
	case wmPaint:
		a.paint()
		return 0
	case wmEraseBkgnd:
		return 1
	case wmHotKey:
		if wp == hotkeyID {
			a.toggle()
		}
		return 0
	case wmTimer:
		switch wp {
		case timerAnim:
			a.tick()
		case timerWelcome:
			pKillTimer.Call(h, timerWelcome)
			a.welcome = false
			a.refreshGhost(true)
		}
		return 0
	case wmAppUpdate:
		a.onUpdate()
		return 0
	case wmAppSent:
		a.onSent()
		return 0
	case wmAppShow:
		a.activate()
		return 0
	case wmAppTray:
		switch uint32(lp & 0xFFFF) {
		case wmLButtonUp:
			a.toggle()
		case wmRButtonUp:
			a.menu()
		}
		return 0
	case wmActivate:
		if h == a.hwnd && wp&0xFFFF == 0 && a.active {
			a.deactivate(false) // clic dans le jeu ou ailleurs : le chat se replie
		}
		return 0
	case wmCtlColorEdit:
		pSetTextColor.Call(wp, colText)
		pSetBkColor.Call(wp, rgb(28, 34, 50))
		return a.brEdit
	case wmCommand:
		if lp == a.edit && (wp>>16)&0xFFFF == enChange && a.prompt == 0 {
			typingNano.Store(time.Now().UnixNano())
		}
		return 0
	case wmLButtonDown:
		x, y := loword(lp), hiword(lp)
		if a.active && x >= a.headerChan.L && x < a.headerChan.R && y >= a.headerChan.T && y < a.headerChan.B {
			a.cycleChannel()
		}
		pSetFocus.Call(a.edit)
		return 0
	case wmMouseWheel:
		if a.active {
			a.scrollBy(int32(int16(wp>>16)) * a.s(40) / 120)
		}
		return 0
	case wmDpiChanged:
		a.updateDPI()
		a.makeFonts()
		a.layout()
		pInvalidateRect.Call(h, 0, 0)
		return 0
	case wmDisplayChange:
		a.layout()
		return 0
	case wmClose:
		a.deactivate(true)
		return 0
	case wmDestroy:
		if h != a.hwnd {
			return 0
		}
		a.removeTray()
		pUnregisterHotKey.Call(h, hotkeyID)
		pPostQuitMessage.Call(0)
		return 0
	}
	if a != nil && a.taskbarMsg != 0 && uint32(msg) == a.taskbarMsg && h == a.trayWnd {
		a.addTray() // l'Explorateur a redémarré : l'icône revient
		return 0
	}
	r, _, _ := pDefWindowProc.Call(h, msg, wp, lp)
	return r
}

func (a *App) scrollBy(d int32) {
	a.scroll += d
	if a.scroll < 0 {
		a.scroll = 0
	}
	if a.scroll > a.s(20000) {
		a.scroll = a.s(20000)
	}
	pInvalidateRect.Call(a.hwnd, 0, 0)
}

// onUpdate : nouvelles données de la boucle réseau.
func (a *App) onUpdate() {
	select {
	case u := <-foundURL: // adresse du site trouvée : gardée pour les prochains lancements
		a.cfg.URL = u
		a.save()
	default:
	}
	a.updateTray()
	if a.active {
		a.model.mu.Lock()
		needPseudo := a.model.Ready && a.model.Me.Name == "" && a.client.Base() != ""
		hasName := a.model.Me.Name != ""
		a.model.mu.Unlock()
		if needPseudo && a.prompt == 0 {
			a.setPrompt(1)
		} else if hasName && a.prompt == 1 && getWindowText(a.edit) == "" {
			a.setPrompt(0)
		}
		pInvalidateRect.Call(a.hwnd, 0, 0)
		return
	}
	a.refreshGhost(false)
}

// preTranslate : touches de la zone de saisie (avant que Windows ne les traite).
func (a *App) preTranslate(m *msgT) bool {
	if m.Message != wmKeyDown || m.Hwnd != a.edit {
		return false
	}
	switch m.WParam {
	case vkReturn:
		if ctrl, _, _ := pGetAsyncKeyState.Call(vkControl); ctrl&0x8000 != 0 {
			return false // Ctrl+Entrée : raccourci global (WM_HOTKEY)
		}
		a.submit()
		return true
	case vkEscape:
		a.model.mu.Lock()
		named := a.model.Me.Name != ""
		a.model.mu.Unlock()
		if a.prompt > 0 && named {
			a.setPrompt(0)
		}
		a.deactivate(true)
		return true
	case vkTab:
		if a.prompt == 0 {
			a.cycleChannel()
		}
		return true
	case vkPrior:
		a.scrollBy(a.s(240))
		return true
	case vkNext:
		a.scrollBy(-a.s(240))
		return true
	}
	return false
}

func (a *App) run() {
	var m msgT
	for {
		r, _, _ := pGetMessage.Call(ptr(&m), 0, 0, 0)
		if int32(r) <= 0 {
			return
		}
		if a.preTranslate(&m) {
			continue
		}
		pTranslateMessage.Call(ptr(&m))
		pDispatchMessage.Call(ptr(&m))
	}
}
