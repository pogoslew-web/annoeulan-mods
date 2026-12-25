package main

import (
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"syscall"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

type spawnSpec struct {
	exe, dir         string
	args             []string
	log              string
	stdin            bool
	console, visible bool
}
type proc struct {
	pid   int
	stdin *os.File
	wait  func() int
}

func inheritable(h windows.Handle) (windows.Handle, error) {
	var d windows.Handle
	p := windows.CurrentProcess()
	err := windows.DuplicateHandle(p, h, p, &d, 0, true, windows.DUPLICATE_SAME_ACCESS)
	return d, err
}

// spawn lance un serveur dans sa propre console, cachée sauf demande contraire.
// Les serveurs Source ont besoin d'une vraie console : leur sortie n'est pas redirigée.
func spawn(s spawnSpec) (*proc, error) {
	line := windows.ComposeCommandLine(append([]string{s.exe}, s.args...))
	app := s.exe
	if e := strings.ToLower(filepath.Ext(s.exe)); e == ".bat" || e == ".cmd" {
		app = filepath.Join(os.Getenv("SystemRoot"), "System32", "cmd.exe")
		line = `"` + app + `" /d /c ""` + s.exe + `""`
	}
	si := &windows.StartupInfoEx{}
	si.Cb = uint32(unsafe.Sizeof(*si))
	si.Flags = windows.STARTF_USESHOWWINDOW
	si.ShowWindow = windows.SW_HIDE
	if s.visible {
		si.ShowWindow = windows.SW_SHOWNORMAL
	}
	p := &proc{}
	var handles []windows.Handle
	defer func() {
		for _, h := range handles {
			windows.CloseHandle(h)
		}
	}()
	if !s.console {
		f, err := os.OpenFile(s.log, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o644)
		if err != nil {
			return nil, err
		}
		defer f.Close()
		out, err := inheritable(windows.Handle(f.Fd()))
		if err != nil {
			return nil, err
		}
		handles = append(handles, out)
		var r *os.File
		if s.stdin {
			if r, p.stdin, err = os.Pipe(); err != nil {
				return nil, err
			}
		} else if r, err = os.Open(os.DevNull); err != nil {
			return nil, err
		}
		defer r.Close()
		in, err := inheritable(windows.Handle(r.Fd()))
		if err != nil {
			return nil, err
		}
		handles = append(handles, in)
		si.Flags |= windows.STARTF_USESTDHANDLES
		si.StdInput, si.StdOutput, si.StdErr = in, out, out
	}
	fail := func(err error) (*proc, error) {
		if p.stdin != nil {
			p.stdin.Close()
		}
		return nil, err
	}
	flags := uint32(windows.CREATE_NEW_CONSOLE | windows.CREATE_NEW_PROCESS_GROUP | windows.CREATE_UNICODE_ENVIRONMENT | windows.CREATE_DEFAULT_ERROR_MODE | windows.EXTENDED_STARTUPINFO_PRESENT)
	al, err := windows.NewProcThreadAttributeList(1)
	if err != nil {
		return fail(err)
	}
	defer al.Delete()
	if len(handles) > 0 { // le jeu n'hérite que de ses propres fichiers, pas du port du panneau
		if err = al.Update(windows.PROC_THREAD_ATTRIBUTE_HANDLE_LIST, unsafe.Pointer(&handles[0]), uintptr(len(handles))*unsafe.Sizeof(handles[0])); err != nil {
			return fail(err)
		}
	}
	si.ProcThreadAttributeList = al.List()
	appW, err := windows.UTF16PtrFromString(app)
	if err != nil {
		return fail(err)
	}
	lineW, err := windows.UTF16PtrFromString(line)
	if err != nil {
		return fail(err)
	}
	dirW, err := windows.UTF16PtrFromString(s.dir)
	if err != nil {
		return fail(err)
	}
	var pi windows.ProcessInformation
	err = windows.CreateProcess(appW, lineW, nil, nil, len(handles) > 0, flags, nil, dirW, &si.StartupInfo, &pi)
	runtime.KeepAlive(handles)
	if err != nil {
		if errors.Is(err, windows.ERROR_ELEVATION_REQUIRED) {
			err = errors.New("Windows demande les droits administrateur pour ce programme : lance le panneau avec un clic droit > Exécuter en tant qu'administrateur")
		}
		return fail(err)
	}
	windows.CloseHandle(pi.Thread)
	p.pid = int(pi.ProcessId)
	p.wait = func() int {
		windows.WaitForSingleObject(pi.Process, windows.INFINITE)
		var code uint32
		windows.GetExitCodeProcess(pi.Process, &code)
		windows.CloseHandle(pi.Process)
		return int(int32(code))
	}
	return p, nil
}

func killTree(pid int) {
	for _, p := range descendants(pid) {
		if h, err := windows.OpenProcess(windows.PROCESS_TERMINATE, false, uint32(p)); err == nil {
			windows.TerminateProcess(h, 1)
			windows.CloseHandle(h)
		}
	}
}

func processTable() map[int]int {
	t := map[int]int{}
	h, err := windows.CreateToolhelp32Snapshot(windows.TH32CS_SNAPPROCESS, 0)
	if err != nil {
		return t
	}
	defer windows.CloseHandle(h)
	e := windows.ProcessEntry32{}
	e.Size = uint32(unsafe.Sizeof(e))
	for err = windows.Process32First(h, &e); err == nil; err = windows.Process32Next(h, &e) {
		t[int(e.ProcessID)] = int(e.ParentProcessID)
	}
	return t
}

func drives() []string {
	l := []string{}
	mask, _ := windows.GetLogicalDrives()
	for i := range 26 {
		if mask&(1<<i) == 0 {
			continue
		}
		d := string(rune('A'+i)) + `:\`
		w, _ := windows.UTF16PtrFromString(d)
		if t := windows.GetDriveType(w); t == windows.DRIVE_FIXED || t == windows.DRIVE_REMOVABLE {
			l = append(l, d)
		}
	}
	return l
}

var awake = make(chan bool, 4)

func init() {
	go func() { // l'état appartient au fil d'exécution : toujours le même
		runtime.LockOSThread()
		f := windows.NewLazySystemDLL("kernel32.dll").NewProc("SetThreadExecutionState")
		for on := range awake {
			v := uintptr(0x80000000)
			if on {
				v |= 1
			}
			f.Call(v)
		}
	}()
}

// keepAwake empêche le PC de se mettre en veille pendant une partie.
func keepAwake(on bool) {
	select {
	case awake <- on:
	default:
	}
}

func shell(verb, file, args string, show int32) error {
	v, _ := windows.UTF16PtrFromString(verb)
	f, _ := windows.UTF16PtrFromString(file)
	var a *uint16
	if args != "" {
		a, _ = windows.UTF16PtrFromString(args)
	}
	return windows.ShellExecute(0, v, f, a, nil, show)
}
func openBrowser(url string) { shell("open", url, "", windows.SW_SHOWNORMAL) }
func openFolder(p string)    { shell("explore", p, "", windows.SW_SHOWNORMAL) }

const runKey = `Software\Microsoft\Windows\CurrentVersion\Run`

func autostartGet() bool {
	k, err := registry.OpenKey(registry.CURRENT_USER, runKey, registry.QUERY_VALUE)
	if err != nil {
		return false
	}
	defer k.Close()
	v, _, err := k.GetStringValue(strings.ReplaceAll(title, " ", ""))
	exe, _ := os.Executable()
	return err == nil && strings.Contains(v, exe)
}
func autostartSet(on bool) error {
	k, _, err := registry.CreateKey(registry.CURRENT_USER, runKey, registry.SET_VALUE)
	if err != nil {
		return err
	}
	defer k.Close()
	if !on {
		k.DeleteValue(strings.ReplaceAll(title, " ", ""))
		return nil
	}
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	return k.SetStringValue(strings.ReplaceAll(title, " ", ""), `"`+exe+`" -discret`)
}

// elevateFirewall relance le panneau en administrateur, juste pour les règles du pare-feu.
func elevateFirewall(dataDir string) error {
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	err = shell("runas", exe, windows.ComposeCommandLine([]string{"-pare-feu", "-donnees", dataDir}), windows.SW_HIDE)
	if errors.Is(err, windows.ERROR_CANCELLED) || errors.Is(err, syscall.Errno(5)) {
		return errors.New("autorisation refusée dans Windows")
	}
	return err
}

func messageBox(title, text string) {
	t, _ := windows.UTF16PtrFromString(title)
	x, _ := windows.UTF16PtrFromString(text)
	windows.MessageBox(0, x, t, windows.MB_OK|windows.MB_ICONINFORMATION|windows.MB_SETFOREGROUND)
}

// 10048 : port déjà pris ; 10013 : pris par un programme qui ne le partage pas, ou réservé par Windows
func portTaken(err error) bool {
	return errors.Is(err, windows.WSAEADDRINUSE) || errors.Is(err, windows.WSAEACCES)
}
