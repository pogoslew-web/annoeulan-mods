package main

import (
	_ "embed"
	"os"
	"os/exec"
	"strconv"
	"syscall"

	"fyne.io/systray"
)

//go:embed web/icone.ico
var icon []byte

func hideWindow(c *exec.Cmd) {
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true, CreationFlags: 0x08000000}
}

// killOld ferme une version d'avant 2.1.0 du programme encore ouverte (même nom, autre processus).
// Les serveurs de jeux qu'elle avait lancés continuent : la nouvelle version les reprend.
func killOld(name string) bool {
	c := exec.Command("taskkill", "/F", "/IM", name, "/FI", "PID ne "+strconv.Itoa(os.Getpid()))
	hideWindow(c)
	return c.Run() == nil
}

func runTray(a *App) {
	go func() { <-a.quit; systray.Quit() }()
	systray.Run(func() {
		systray.SetIcon(icon)
		systray.SetTooltip(title)
		open := systray.AddMenuItem("Ouvrir le panneau", "")
		systray.AddSeparator()
		quit := systray.AddMenuItem("Tout arrêter et quitter", "Arrête les serveurs de jeu puis le panneau")
		home := func() { go openBrowser(a.panelURL()) }
		systray.SetOnTapped(home)
		go func() {
			for {
				select {
				case <-open.ClickedCh:
					home()
				case <-quit.ClickedCh:
					quit.Disable()
					quit.SetTitle("Arrêt des serveurs…")
					go a.shutdown(true)
				case <-a.quit:
					return
				}
			}
		}()
	}, func() {})
}
