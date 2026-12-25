package main

// Icône près de l'horloge : clic = écrire, clic droit = réglages. Pastille rouge quand des messages attendent.

import (
	"time"
	"unsafe"
)

// makeIcon : icône Windows à partir du dessin commun (icon.go).
func makeIcon(size int32, unread bool) uintptr {
	n := int(size)
	if n < 16 {
		n = 16
	}
	px := iconPixels(n, unread)
	bi := bitmapInfoHeader{Width: int32(n), Height: -int32(n), Planes: 1, BitCount: 32}
	bi.Size = uint32(unsafe.Sizeof(bi))
	var bits unsafe.Pointer
	color, _, _ := pCreateDIBSection.Call(0, ptr(&bi), 0, uintptr(unsafe.Pointer(&bits)), 0, 0)
	if color == 0 || bits == nil {
		return 0
	}
	copy(unsafe.Slice((*uint32)(bits), n*n), px)
	zero := make([]byte, ((n+15)/16*2)*n) // masque monochrome vide (la transparence vient du canal alpha)
	mask, _, _ := pCreateBitmap.Call(uintptr(n), uintptr(n), 1, 1, uintptr(unsafe.Pointer(&zero[0])))
	ii := iconInfo{Icon: 1, Mask: mask, Color: color}
	h, _, _ := pCreateIconIndirect.Call(ptr(&ii))
	pDeleteObject.Call(color)
	pDeleteObject.Call(mask)
	return h
}

func (a *App) nid() notifyIconData {
	d := notifyIconData{Wnd: a.trayWnd, ID: 1}
	d.Size = uint32(unsafe.Sizeof(d))
	return d
}

func (a *App) tip() string {
	a.model.mu.Lock()
	defer a.model.mu.Unlock()
	t := "Chat de la LAN"
	if a.model.Me.Name != "" {
		t += " — " + a.model.Me.Name
	}
	if a.model.Unread > 0 {
		t += "\n" + itoa(a.model.Unread) + " message(s) non lu(s)"
	}
	if a.model.Status != "" {
		t += "\n" + a.model.Status
	}
	if a.hotkeyOK {
		t += "\nCtrl+Entrée pour écrire"
	}
	return t
}

func (a *App) addTray() {
	d := a.nid()
	d.Flags = nifMessage | nifIcon | nifTip
	d.CallbackMessage = wmAppTray
	d.Icon = a.icoNormal
	u16copy(d.Tip[:], a.tip())
	pShellNotifyIcon.Call(nimAdd, ptr(&d))
}

func (a *App) removeTray() {
	d := a.nid()
	pShellNotifyIcon.Call(nimDelete, ptr(&d))
}

func (a *App) updateTray() {
	a.model.mu.Lock()
	unread := a.model.Unread > 0 && !a.active
	a.model.mu.Unlock()
	d := a.nid()
	d.Flags = nifTip | nifIcon
	d.Icon = a.icoNormal
	if unread {
		d.Icon = a.icoUnread
	}
	u16copy(d.Tip[:], a.tip())
	pShellNotifyIcon.Call(nimModify, ptr(&d))
}

// balloon : notification Windows depuis l'icône (premier lancement, raccourci indisponible…).
func (a *App) balloon(title, text string) {
	d := a.nid()
	d.Flags = nifInfo
	d.InfoFlags = niifInfo | niifNoSound
	u16copy(d.InfoTitle[:], title)
	u16copy(d.Info[:], text)
	pShellNotifyIcon.Call(nimModify, ptr(&d))
}

// ---------- menu (clic droit) ----------

const (
	idWrite    = 100
	idChan     = 110 // + n
	idCorner   = 200 // + 0..3
	idScreen   = 210 // + n
	idSize     = 220 // + 0..2
	idOpacity  = 230 // + 0..3
	idFade     = 240
	idAlways   = 241
	idSound    = 250
	idSoundAll = 251
	idStartup  = 260
	idSite     = 270
	idQuit     = 280
)

var corners = []struct{ id, label string }{
	{CornerTopLeft, "En haut à gauche"}, {CornerTopRight, "En haut à droite"},
	{CornerBottomLeft, "En bas à gauche"}, {CornerBottomRight, "En bas à droite"},
}
var opacities = []int{60, 75, 88, 100}

func appendItem(m uintptr, id int, label string, checked, grayed bool) {
	f := uintptr(mfString)
	if checked {
		f |= mfChecked
	}
	if grayed {
		f |= mfGrayed
	}
	pAppendMenu.Call(m, f, uintptr(id), uintptr(unsafe.Pointer(u16(label))))
}

func appendSub(m, sub uintptr, label string) {
	pAppendMenu.Call(m, mfPopup, sub, uintptr(unsafe.Pointer(u16(label))))
}

func sep(m uintptr) { pAppendMenu.Call(m, mfSeparator, 0, 0) }

func newMenu() uintptr { h, _, _ := pCreatePopupMenu.Call(); return h }

func (a *App) menu() {
	a.model.mu.Lock()
	chans := append([]Channel(nil), a.model.Channels...)
	cur := a.model.Channel
	me := a.model.Me.Name
	a.model.mu.Unlock()

	m := newMenu()
	defer pDestroyMenu.Call(m)
	write := "Écrire dans le chat"
	if a.hotkeyOK {
		write += "\tCtrl+Entrée"
	}
	appendItem(m, idWrite, write, false, false)
	sep(m)
	if len(chans) > 0 {
		sm := newMenu()
		for i, c := range chans {
			appendItem(sm, idChan+i, "# "+c.Name, c.ID == cur, false)
		}
		appendSub(m, sm, "Salon affiché")
	}
	pm := newMenu()
	for i, c := range corners {
		appendItem(pm, idCorner+i, c.label, a.cfg.Corner == c.id, false)
	}
	if ms := monitors(); len(ms) > 1 {
		sep(pm)
		for i := range ms {
			l := "Écran " + itoa(i+1)
			if i == 0 {
				l += " (principal)"
			}
			appendItem(pm, idScreen+i, l, a.cfg.Screen == i, false)
		}
	}
	appendSub(m, pm, "Position")
	zm := newMenu()
	for i, l := range []string{"Petite", "Moyenne", "Grande"} {
		appendItem(zm, idSize+i, l, a.cfg.Size == i, false)
	}
	appendSub(m, zm, "Taille")
	om := newMenu()
	for i, o := range opacities {
		appendItem(om, idOpacity+i, itoa(o)+" %", a.cfg.Opacity == o, false)
	}
	appendSub(m, om, "Opacité")
	mm := newMenu()
	appendItem(mm, idFade, "Apparaissent puis s'effacent", !a.cfg.Always, false)
	appendItem(mm, idAlways, "Derniers messages toujours affichés", a.cfg.Always, false)
	appendSub(m, mm, "Messages")
	snd := newMenu()
	appendItem(snd, idSound, "Mentions (@pseudo) et annonces", a.cfg.Sound, false)
	appendItem(snd, idSoundAll, "Chaque message", a.cfg.SoundAll, false)
	appendSub(m, snd, "Son")
	appendItem(m, idStartup, "Lancer avec Windows", startupEnabled(), false)
	sep(m)
	who := "Pseudo : " + me
	if me == "" {
		who = "Pas encore de pseudo"
	}
	appendItem(m, 0, who, false, true)
	appendItem(m, idSite, "Ouvrir le site de la LAN", false, a.client.Base() == "")
	appendItem(m, idQuit, "Quitter", false, false)

	var pt point
	pGetCursorPos.Call(ptr(&pt))
	pSetForegroundWindow.Call(a.trayWnd) // sinon le menu ne se ferme pas en cliquant ailleurs
	r, _, _ := pTrackPopupMenu.Call(m, tpmRightButton|tpmReturnCmd|tpmNoNotify, uintptr(pt.X), uintptr(pt.Y), 0, a.trayWnd, 0)
	pPostMessage.Call(a.trayWnd, wmNull, 0, 0)
	a.command(int(r), chans)
}

func (a *App) command(id int, chans []Channel) {
	relayout := false
	switch {
	case id == 0:
		return
	case id == idWrite:
		a.activate()
		return
	case id >= idChan && id < idChan+len(chans):
		a.model.mu.Lock()
		a.model.setChannel(chans[id-idChan].ID)
		a.model.mu.Unlock()
		a.cfg.Channel = chans[id-idChan].ID
		a.poke()
	case id >= idCorner && id < idCorner+4:
		a.cfg.Corner = corners[id-idCorner].id
		relayout = true
	case id >= idScreen && id < idScreen+9:
		a.cfg.Screen = id - idScreen
		relayout = true
	case id >= idSize && id < idSize+3:
		a.cfg.Size = id - idSize
		a.makeFonts()
		relayout = true
	case id >= idOpacity && id < idOpacity+4:
		a.cfg.Opacity = opacities[id-idOpacity]
	case id == idFade:
		a.cfg.Always = false
	case id == idAlways:
		a.cfg.Always = true
	case id == idSound:
		a.cfg.Sound = !a.cfg.Sound
	case id == idSoundAll:
		a.cfg.SoundAll = !a.cfg.SoundAll
	case id == idStartup:
		if !setStartup(!startupEnabled(), a.exe) {
			messageBox("Impossible de modifier le lancement avec Windows.", "Chat de la LAN", 0x30)
		}
		return
	case id == idSite:
		openURL(a.client.Base())
		return
	case id == idQuit:
		pDestroyWindow.Call(a.hwnd)
		return
	}
	a.save()
	if relayout {
		a.layout()
	}
	if a.active {
		a.setAlpha(1)
		pInvalidateRect.Call(a.hwnd, 0, 0)
		return
	}
	// aperçu immédiat du réglage : la dernière bulle (ou un exemple) s'affiche quelques secondes
	a.preview()
}

func (a *App) preview() {
	a.model.mu.Lock()
	last := a.model.lastMessages(1)
	now := time.Now()
	t := Toast{Msg: Message{Name: "Aperçu", Text: "Voici à quoi ressemblent les messages."}, Kind: KindNormal, Born: now, Until: now.Add(4 * time.Second)}
	if len(last) == 1 {
		t.Msg, t.Kind = last[0].Msg, last[0].Kind
	}
	a.model.Toasts = append(a.model.Toasts, t)
	a.model.touch()
	a.model.mu.Unlock()
	a.refreshGhost(true)
}
