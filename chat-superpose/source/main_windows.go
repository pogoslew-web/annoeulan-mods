package main

import (
	"crypto/rand"
	"encoding/hex"
	"os"
	"runtime"
	"sync/atomic"
	"syscall"
	"time"
	"unsafe"
)

const timerWelcome = 2

var (
	activeFlag atomic.Bool  // mode écriture (lu par la boucle réseau)
	typingNano atomic.Int64 // dernière frappe (indicateur « écrit… »)
	soundMode  atomic.Int32 // 0 aucun, 1 mentions et annonces, 2 chaque message
	foundURL   = make(chan string, 1)
	startAlt   []string // adresses de secours lues au démarrage (lues ensuite par la boucle réseau seulement)
)

func init() { runtime.LockOSThread() } // toute l'interface Windows reste sur ce fil

func main() {
	// un seul chat à la fois : un deuxième lancement ouvre simplement celui qui tourne
	if _, _, err := pCreateMutex.Call(0, 0, uintptr(unsafe.Pointer(u16(`Local\AnnoeuLAN-chat-superpose`)))); err == syscall.Errno(errorAlreadyExists) {
		if h, _, _ := pFindWindow.Call(uintptr(unsafe.Pointer(u16(className))), 0); h != 0 {
			pPostMessage.Call(h, wmAppShow, 0, 0)
		}
		return
	}

	path := configPath()
	cfg := loadConfig(path)
	if t, err := readOwnTrailer(); err == nil {
		applyTrailer(&cfg, t)
	}
	if cfg.Dev == "" {
		b := make([]byte, 16)
		_, _ = rand.Read(b)
		cfg.Dev = hex.EncodeToString(b)
	}
	_ = saveConfig(path, cfg)
	exe, _ := os.Executable()

	startAlt = append([]string(nil), cfg.Alt...)
	app = &App{cfg: cfg, cfgPath: path, exe: exe, model: NewModel(cfg.Channel), client: NewClient(cfg.URL, cfg.Dev), wake: make(chan struct{}, 1), welcome: true}
	app.syncFlags()
	if err := app.createWindow(); err != nil {
		messageBox("Le chat de la LAN n'a pas pu démarrer : "+err.Error(), "Chat de la LAN", 0x10)
		return
	}
	app.refreshGhost(true)
	pSetTimer.Call(app.hwnd, timerWelcome, 9000, 0)
	if !app.hotkeyOK {
		app.balloon("Chat de la LAN", "Ctrl+Entrée est déjà utilisé par un autre programme : clique sur cette icône pour écrire.")
	}
	go app.netLoop()
	app.run()
}

func (a *App) syncFlags() {
	switch {
	case a.cfg.SoundAll:
		soundMode.Store(2)
	case a.cfg.Sound:
		soundMode.Store(1)
	default:
		soundMode.Store(0)
	}
}

func notifySound(mention bool) {
	alias := "Notification.IM"
	if mention {
		alias = "Notification.Default"
	}
	if r, _, _ := pPlaySound.Call(uintptr(unsafe.Pointer(u16(alias))), 0, sndAlias|sndAsync|sndNoDefault); r == 0 {
		playSound("SystemNotification")
	}
}

// candidates : derniers recours si le programme ne connaît pas le site (copié sur une clé USB…).
var candidates = []string{"http://localhost/annoeulan-mods/", "http://localhost/annoeulan/", "http://169.254.1.10/annoeulan-mods/", "http://169.254.1.10/annoeulan/"}

// locate cherche le site : adresse enregistrée, adresses de secours (nom du PC serveur…), puis les PC de la LAN.
// Utile avec un serveur DHCP : le PC serveur peut avoir changé d'adresse depuis le téléchargement.
func (a *App) locate() string {
	known := append(append([]string{a.client.Base()}, startAlt...), candidates...)
	return discover(known, localHosts(), func(u string) bool {
		c := NewClient(u, a.client.Dev)
		c.HTTP.Timeout = 2 * time.Second
		_, err := c.Pseudo()
		return err == nil
	})
}

// netLoop : lit le chat toutes les 1 à 2 secondes (réponse minuscule quand rien n'a changé).
func (a *App) netLoop() {
	var lastPseudo, lastSearch time.Time
	fails := 0
	for {
		if a.client.Base() == "" {
			if u := a.locate(); u != "" {
				a.client.SetBase(u)
				select {
				case foundURL <- u:
				default:
				}
				pPostMessage.Call(a.hwnd, wmAppUpdate, 0, 0)
			} else {
				a.model.mu.Lock()
				a.model.Status = "Site de la LAN introuvable sur le réseau : vérifie le câble, ou retélécharge le chat depuis le site."
				a.model.Ready = true
				a.model.touch()
				a.model.mu.Unlock()
				pPostMessage.Call(a.hwnd, wmAppUpdate, 0, 0)
				a.wait(15 * time.Second)
				continue
			}
		}
		active := activeFlag.Load()
		now := time.Now()
		if now.Sub(lastPseudo) > time.Minute || (active && a.needName()) && now.Sub(lastPseudo) > 3*time.Second {
			if p, err := a.client.Pseudo(); err == nil {
				lastPseudo = now
				a.model.mu.Lock()
				a.model.Me = p.Me
				a.model.touch()
				a.model.mu.Unlock()
			}
		}
		a.model.mu.Lock()
		ch, rev, prev := a.model.Channel, a.model.Rev, a.model.Prev
		a.model.mu.Unlock()
		typing := time.Since(time.Unix(0, typingNano.Load())) < 4*time.Second
		st, err := a.client.State(ch, rev, prev, typing)
		if err != nil {
			fails++
			a.model.mu.Lock()
			if fails >= 2 {
				a.model.Status = friendly(err)
				a.model.touch()
			}
			a.model.mu.Unlock()
			pPostMessage.Call(a.hwnd, wmAppUpdate, 0, 0)
			// serveur injoignable (pas une erreur du site) : il a peut-être changé d'adresse (DHCP), on le cherche
			if _, isSrv := err.(ErrServer); !isSrv && fails >= 3 && time.Since(lastSearch) > 30*time.Second {
				lastSearch = time.Now()
				if u := a.locate(); u != "" && u != a.client.Base() {
					a.client.SetBase(u)
					select {
					case foundURL <- u:
					default:
					}
					fails = 0
					continue
				}
			}
			a.wait(time.Duration(min(10, 2*fails)) * time.Second)
			continue
		}
		fails = 0
		var added []Toast
		a.model.mu.Lock()
		if a.model.Status != "" {
			a.model.Status = ""
			a.model.touch()
		}
		if st.Same || st.Ch == a.model.Channel {
			added = a.model.applyState(st, now, active)
		}
		others := a.model.othersToCheck()
		a.model.mu.Unlock()
		for _, o := range others {
			if s2, err := a.client.State(o, 0, 0, false); err == nil {
				a.model.mu.Lock()
				added = append(added, a.model.ingest(o, s2.Messages, now, active)...)
				a.model.mu.Unlock()
			}
		}
		if len(added) > 0 && !active {
			loud := false
			for _, t := range added {
				if t.Kind != KindNormal {
					loud = true
				}
			}
			switch m := soundMode.Load(); {
			case m == 2:
				notifySound(loud)
			case m == 1 && loud:
				notifySound(true)
			}
		}
		pPostMessage.Call(a.hwnd, wmAppUpdate, 0, 0)
		if active {
			a.wait(time.Second)
		} else {
			a.wait(2 * time.Second)
		}
	}
}

func (a *App) needName() bool {
	a.model.mu.Lock()
	defer a.model.mu.Unlock()
	return a.model.Me.Name == ""
}

func (a *App) wait(d time.Duration) {
	select {
	case <-a.wake:
	case <-time.After(d):
	}
}
