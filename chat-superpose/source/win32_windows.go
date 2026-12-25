package main

// Appels Windows (user32, gdi32, shell32, kernel32, winmm, advapi32) : uniquement la bibliothèque standard,
// aucune dépendance à télécharger.

import (
	"syscall"
	"unsafe"
)

var (
	user32   = syscall.NewLazyDLL("user32.dll")
	gdi32    = syscall.NewLazyDLL("gdi32.dll")
	shell32  = syscall.NewLazyDLL("shell32.dll")
	kernel32 = syscall.NewLazyDLL("kernel32.dll")
	winmm    = syscall.NewLazyDLL("winmm.dll")
	advapi32 = syscall.NewLazyDLL("advapi32.dll")

	pRegisterClassEx            = user32.NewProc("RegisterClassExW")
	pCreateWindowEx             = user32.NewProc("CreateWindowExW")
	pDefWindowProc              = user32.NewProc("DefWindowProcW")
	pDestroyWindow              = user32.NewProc("DestroyWindow")
	pGetMessage                 = user32.NewProc("GetMessageW")
	pTranslateMessage           = user32.NewProc("TranslateMessage")
	pDispatchMessage            = user32.NewProc("DispatchMessageW")
	pPostQuitMessage            = user32.NewProc("PostQuitMessage")
	pPostMessage                = user32.NewProc("PostMessageW")
	pSendMessage                = user32.NewProc("SendMessageW")
	pShowWindow                 = user32.NewProc("ShowWindow")
	pIsWindowVisible            = user32.NewProc("IsWindowVisible")
	pIsWindow                   = user32.NewProc("IsWindow")
	pInvalidateRect             = user32.NewProc("InvalidateRect")
	pUpdateWindow               = user32.NewProc("UpdateWindow")
	pBeginPaint                 = user32.NewProc("BeginPaint")
	pEndPaint                   = user32.NewProc("EndPaint")
	pGetClientRect              = user32.NewProc("GetClientRect")
	pFillRect                   = user32.NewProc("FillRect")
	pDrawText                   = user32.NewProc("DrawTextW")
	pSetLayeredWindowAttributes = user32.NewProc("SetLayeredWindowAttributes")
	pSetWindowPos               = user32.NewProc("SetWindowPos")
	pMoveWindow                 = user32.NewProc("MoveWindow")
	pGetWindowLongPtr           = user32.NewProc("GetWindowLongPtrW")
	pSetWindowLongPtr           = user32.NewProc("SetWindowLongPtrW")
	pRegisterHotKey             = user32.NewProc("RegisterHotKey")
	pUnregisterHotKey           = user32.NewProc("UnregisterHotKey")
	pSetForegroundWindow        = user32.NewProc("SetForegroundWindow")
	pGetForegroundWindow        = user32.NewProc("GetForegroundWindow")
	pBringWindowToTop           = user32.NewProc("BringWindowToTop")
	pSetFocus                   = user32.NewProc("SetFocus")
	pSetTimer                   = user32.NewProc("SetTimer")
	pKillTimer                  = user32.NewProc("KillTimer")
	pCreatePopupMenu            = user32.NewProc("CreatePopupMenu")
	pAppendMenu                 = user32.NewProc("AppendMenuW")
	pTrackPopupMenu             = user32.NewProc("TrackPopupMenu")
	pDestroyMenu                = user32.NewProc("DestroyMenu")
	pGetCursorPos               = user32.NewProc("GetCursorPos")
	pLoadCursor                 = user32.NewProc("LoadCursorW")
	pSetCursor                  = user32.NewProc("SetCursor")
	pEnumDisplayMonitors        = user32.NewProc("EnumDisplayMonitors")
	pGetMonitorInfo             = user32.NewProc("GetMonitorInfoW")
	pGetWindowText              = user32.NewProc("GetWindowTextW")
	pGetWindowTextLength        = user32.NewProc("GetWindowTextLengthW")
	pSetWindowText              = user32.NewProc("SetWindowTextW")
	pCreateIconIndirect         = user32.NewProc("CreateIconIndirect")
	pDestroyIcon                = user32.NewProc("DestroyIcon")
	pFindWindow                 = user32.NewProc("FindWindowW")
	pMessageBox                 = user32.NewProc("MessageBoxW")
	pGetDpiForWindow            = user32.NewProc("GetDpiForWindow")
	pGetDpiForSystem            = user32.NewProc("GetDpiForSystem")
	pScreenToClient             = user32.NewProc("ScreenToClient")
	pGetAsyncKeyState           = user32.NewProc("GetAsyncKeyState")

	pCreateFont             = gdi32.NewProc("CreateFontW")
	pSelectObject           = gdi32.NewProc("SelectObject")
	pDeleteObject           = gdi32.NewProc("DeleteObject")
	pSetTextColor           = gdi32.NewProc("SetTextColor")
	pSetBkColor             = gdi32.NewProc("SetBkColor")
	pSetBkMode              = gdi32.NewProc("SetBkMode")
	pCreateSolidBrush       = gdi32.NewProc("CreateSolidBrush")
	pCreatePen              = gdi32.NewProc("CreatePen")
	pCreateCompatibleDC     = gdi32.NewProc("CreateCompatibleDC")
	pCreateCompatibleBitmap = gdi32.NewProc("CreateCompatibleBitmap")
	pCreateDIBSection       = gdi32.NewProc("CreateDIBSection")
	pBitBlt                 = gdi32.NewProc("BitBlt")
	pDeleteDC               = gdi32.NewProc("DeleteDC")
	pRoundRect              = gdi32.NewProc("RoundRect")
	pCreateBitmap           = gdi32.NewProc("CreateBitmap")
	pGetStockObject         = gdi32.NewProc("GetStockObject")

	pShellNotifyIcon = shell32.NewProc("Shell_NotifyIconW")
	pShellExecute    = shell32.NewProc("ShellExecuteW")

	pCreateMutex     = kernel32.NewProc("CreateMutexW")
	pGetModuleHandle = kernel32.NewProc("GetModuleHandleW")

	pPlaySound = winmm.NewProc("PlaySoundW")

	pRegCreateKeyEx  = advapi32.NewProc("RegCreateKeyExW")
	pRegSetValueEx   = advapi32.NewProc("RegSetValueExW")
	pRegQueryValueEx = advapi32.NewProc("RegQueryValueExW")
	pRegDeleteValue  = advapi32.NewProc("RegDeleteValueW")
	pRegCloseKey     = advapi32.NewProc("RegCloseKey")
)

const (
	wsPopup         = 0x80000000
	wsChild         = 0x40000000
	wsVisible       = 0x10000000
	wsClipChildren  = 0x02000000
	wsExLayered     = 0x00080000
	wsExTopmost     = 0x00000008
	wsExToolWindow  = 0x00000080
	wsExTransparent = 0x00000020
	wsExNoActivate  = 0x08000000

	gwlExStyle = -20

	lwaColorKey = 1
	lwaAlpha    = 2

	swHide           = 0
	swShowNoActivate = 4
	swShow           = 5

	swpNoSize       = 0x0001
	swpNoMove       = 0x0002
	swpNoZOrder     = 0x0004
	swpNoActivate   = 0x0010
	swpFrameChanged = 0x0020
	swpShowWindow   = 0x0040

	wmDestroy       = 0x0002
	wmSize          = 0x0005
	wmActivate      = 0x0006
	wmPaint         = 0x000F
	wmClose         = 0x0010
	wmEraseBkgnd    = 0x0014
	wmSetCursor     = 0x0020
	wmSetFont       = 0x0030
	wmDisplayChange = 0x007E
	wmKeyDown       = 0x0100
	wmChar          = 0x0102
	wmSysKeyDown    = 0x0104
	wmCommand       = 0x0111
	wmTimer         = 0x0113
	wmCtlColorEdit  = 0x0133
	wmLButtonDown   = 0x0201
	wmLButtonUp     = 0x0202
	wmRButtonUp     = 0x0205
	wmMouseWheel    = 0x020A
	wmHotKey        = 0x0312
	wmDpiChanged    = 0x02E0
	wmApp           = 0x8000
	wmNull          = 0x0000

	modControl  = 0x0002
	modNoRepeat = 0x4000
	vkReturn    = 0x0D
	vkEscape    = 0x1B
	vkTab       = 0x09
	vkPrior     = 0x21
	vkNext      = 0x22
	vkShift     = 0x10
	vkControl   = 0x11

	esAutoHScroll     = 0x0080
	emSetLimitText    = 0x00C5
	emSetPasswordChar = 0x00CC
	emSetMargins      = 0x00D3
	emSetCueBanner    = 0x1501
	ecLeftMargin      = 1
	ecRightMargin     = 2

	dtLeft        = 0x0000
	dtRight       = 0x0002
	dtVCenter     = 0x0004
	dtWordBreak   = 0x0010
	dtSingleLine  = 0x0020
	dtNoClip      = 0x0100
	dtCalcRect    = 0x0400
	dtNoPrefix    = 0x0800
	dtEditControl = 0x2000
	dtEndEllipsis = 0x8000

	bkTransparent = 1

	nimAdd      = 0
	nimModify   = 1
	nimDelete   = 2
	nifMessage  = 0x01
	nifIcon     = 0x02
	nifTip      = 0x04
	nifInfo     = 0x10
	niifInfo    = 0x01
	niifNoSound = 0x10

	mfString       = 0x0000
	mfGrayed       = 0x0001
	mfChecked      = 0x0008
	mfPopup        = 0x0010
	mfSeparator    = 0x0800
	tpmRightButton = 0x0002
	tpmReturnCmd   = 0x0100
	tpmNoNotify    = 0x0080

	sndAsync     = 0x0001
	sndNoDefault = 0x0002
	sndAlias     = 0x00010000

	idcArrow = 32512
	idcHand  = 32649

	errorAlreadyExists = 183

	hkeyCurrentUser = 0x80000001
	keySetValue     = 0x0002
	keyQueryValue   = 0x0001
	regSz           = 1
)

type point struct{ X, Y int32 }

type rect struct{ L, T, R, B int32 }

type wndClassEx struct {
	Size       uint32
	Style      uint32
	WndProc    uintptr
	ClsExtra   int32
	WndExtra   int32
	Instance   uintptr
	Icon       uintptr
	Cursor     uintptr
	Background uintptr
	MenuName   *uint16
	ClassName  *uint16
	IconSm     uintptr
}

type msgT struct {
	Hwnd    uintptr
	Message uint32
	WParam  uintptr
	LParam  uintptr
	Time    uint32
	Pt      point
	Private uint32
}

type paintStruct struct {
	Hdc       uintptr
	Erase     int32
	RcPaint   rect
	Restore   int32
	IncUpdate int32
	Reserved  [32]byte
}

type monitorInfo struct {
	Size    uint32
	Monitor rect
	Work    rect
	Flags   uint32
}

type notifyIconData struct {
	Size            uint32
	Wnd             uintptr
	ID              uint32
	Flags           uint32
	CallbackMessage uint32
	Icon            uintptr
	Tip             [128]uint16
	State           uint32
	StateMask       uint32
	Info            [256]uint16
	Version         uint32
	InfoTitle       [64]uint16
	InfoFlags       uint32
	GUIDItem        [16]byte
	BalloonIcon     uintptr
}

type iconInfo struct {
	Icon     int32
	XHotspot uint32
	YHotspot uint32
	Mask     uintptr
	Color    uintptr
}

type bitmapInfoHeader struct {
	Size          uint32
	Width         int32
	Height        int32
	Planes        uint16
	BitCount      uint16
	Compression   uint32
	SizeImage     uint32
	XPelsPerMeter int32
	YPelsPerMeter int32
	ClrUsed       uint32
	ClrImportant  uint32
}

func u16(s string) *uint16 { p, _ := syscall.UTF16PtrFromString(s); return p }

func u16copy(dst []uint16, s string) {
	w, _ := syscall.UTF16FromString(s)
	if len(w) > len(dst) {
		w = w[:len(dst)]
		w[len(w)-1] = 0
	}
	copy(dst, w)
}

func rgb(r, g, b uint8) uintptr { return uintptr(r) | uintptr(g)<<8 | uintptr(b)<<16 }

func ptr[T any](p *T) uintptr { return uintptr(unsafe.Pointer(p)) }

func loword(x uintptr) int32 { return int32(int16(x & 0xFFFF)) }
func hiword(x uintptr) int32 { return int32(int16((x >> 16) & 0xFFFF)) }

func getWindowText(h uintptr) string {
	n, _, _ := pGetWindowTextLength.Call(h)
	if n == 0 {
		return ""
	}
	buf := make([]uint16, n+1)
	pGetWindowText.Call(h, ptr(&buf[0]), n+1)
	return syscall.UTF16ToString(buf)
}

func messageBox(text, title string, flags uintptr) {
	pMessageBox.Call(0, uintptr(unsafe.Pointer(u16(text))), uintptr(unsafe.Pointer(u16(title))), flags)
}

func openURL(u string) {
	pShellExecute.Call(0, uintptr(unsafe.Pointer(u16("open"))), uintptr(unsafe.Pointer(u16(u))), 0, 0, swShow)
}

func playSound(alias string) {
	pPlaySound.Call(uintptr(unsafe.Pointer(u16(alias))), 0, sndAlias|sndAsync|sndNoDefault)
}

var (
	pRegisterWindowMessage = user32.NewProc("RegisterWindowMessageW")
	pCreateRectRgn         = gdi32.NewProc("CreateRectRgn")
	pSelectClipRgn         = gdi32.NewProc("SelectClipRgn")
	pLoadIcon              = user32.NewProc("LoadIconW")
)

// ---------- lancement avec Windows (clé Run de l'utilisateur, sans droits administrateur) ----------

const runKey = `Software\Microsoft\Windows\CurrentVersion\Run`
const runValue = "AnnoeuLAN chat"

func openRunKey(access uintptr) (uintptr, bool) {
	var k uintptr
	r, _, _ := pRegCreateKeyEx.Call(hkeyCurrentUser, uintptr(unsafe.Pointer(u16(runKey))), 0, 0, 0, access, 0, ptr(&k), 0)
	return k, r == 0
}

func startupEnabled() bool {
	k, ok := openRunKey(keyQueryValue)
	if !ok {
		return false
	}
	defer pRegCloseKey.Call(k)
	r, _, _ := pRegQueryValueEx.Call(k, uintptr(unsafe.Pointer(u16(runValue))), 0, 0, 0, 0)
	return r == 0
}

func setStartup(on bool, exe string) bool {
	k, ok := openRunKey(keySetValue)
	if !ok {
		return false
	}
	defer pRegCloseKey.Call(k)
	if !on {
		r, _, _ := pRegDeleteValue.Call(k, uintptr(unsafe.Pointer(u16(runValue))))
		return r == 0 || r == 2
	}
	v, _ := syscall.UTF16FromString(`"` + exe + `"`)
	r, _, _ := pRegSetValueEx.Call(k, uintptr(unsafe.Pointer(u16(runValue))), 0, regSz, ptr(&v[0]), uintptr(len(v)*2))
	return r == 0
}
