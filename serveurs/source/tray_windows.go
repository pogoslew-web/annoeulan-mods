package main

import (
	_ "embed"
	"fmt"
	"os/exec"
	"syscall"

	"fyne.io/systray"
)

//go:embed web/icone.ico
var icon []byte

func hideWindow(c *exec.Cmd) {
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true, CreationFlags: 0x08000000}
}

func runTray(a *App) {
	go func() { <-a.quit; systray.Quit() }()
	systray.Run(func() {
		systray.SetIcon(icon)
		systray.SetTooltip(title)
		open := systray.AddMenuItem("Ouvrir le panneau", "")
		systray.AddSeparator()
		quit := systray.AddMenuItem("Tout arrêter et quitter", "Arrête les serveurs de jeu puis le panneau")
		home := func() { openBrowser(fmt.Sprintf("http://localhost:%d/", a.port)) }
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
