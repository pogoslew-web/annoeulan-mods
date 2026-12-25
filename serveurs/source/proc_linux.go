//go:build !windows

package main

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
)

type spawnSpec struct {
	exe, dir         string
	args             []string
	log              string // sortie du programme
	stdin            bool
	console, visible bool
}
type proc struct {
	pid   int
	stdin *os.File
	wait  func() int
}

func spawn(s spawnSpec) (*proc, error) {
	if strings.HasSuffix(s.exe, ".exe") { // essais des serveurs Windows sous Linux
		s.args = append([]string{s.exe}, s.args...)
		s.exe = "wine"
	}
	c := exec.Command(s.exe, s.args...)
	c.Dir = s.dir
	c.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	f, err := os.OpenFile(s.log, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o644)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	c.Stdout, c.Stderr = f, f
	p := &proc{}
	if s.stdin {
		r, w, err := os.Pipe()
		if err != nil {
			return nil, err
		}
		defer r.Close()
		c.Stdin, p.stdin = r, w
	}
	if err := c.Start(); err != nil {
		return nil, err
	}
	p.pid = c.Process.Pid
	p.wait = func() int { c.Wait(); return c.ProcessState.ExitCode() }
	return p, nil
}

func killTree(pid int) {
	for _, p := range descendants(pid) {
		syscall.Kill(p, syscall.SIGKILL)
	}
}

// processTable : PID → PID parent
func processTable() map[int]int {
	t := map[int]int{}
	l, _ := filepath.Glob("/proc/[0-9]*/stat")
	for _, f := range l {
		b, err := os.ReadFile(f)
		if err != nil {
			continue
		}
		s := string(b)
		pid, _ := strconv.Atoi(s[:strings.IndexByte(s, ' ')])
		if x := strings.Fields(s[strings.LastIndexByte(s, ')')+1:]); len(x) > 1 {
			t[pid], _ = strconv.Atoi(x[1])
		}
	}
	return t
}

func drives() []string              { return []string{"/"} }
func keepAwake(bool)                {}
func openBrowser(url string)        { exec.Command("xdg-open", url).Start() }
func openFolder(p string)           { exec.Command("xdg-open", p).Start() }
func autostartGet() bool            { return false }
func autostartSet(bool) error       { return errWindows }
func elevateFirewall(string) error  { return errWindows }
func messageBox(title, text string) { os.Stderr.WriteString(title + " : " + text + "\n") }
func isAdminProcess() bool          { return false }
func runTray(app *App)              { <-app.quit }

func hideWindow(*exec.Cmd) {}

func killOld(string) bool { return false }

func portTaken(err error) bool { return errors.Is(err, syscall.EADDRINUSE) }
