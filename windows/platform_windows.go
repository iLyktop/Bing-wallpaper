//go:build windows

package main

import (
	"fmt"
	"os"
	"path/filepath"
	"syscall"
	"unsafe"
)

var (
	user32                    = syscall.NewLazyDLL("user32.dll")
	procSystemParametersInfoW = user32.NewProc("SystemParametersInfoW")
	procMessageBoxW           = user32.NewProc("MessageBoxW")

	advapi32            = syscall.NewLazyDLL("advapi32.dll")
	procRegOpenKeyExW   = advapi32.NewProc("RegOpenKeyExW")
	procRegSetValueExW  = advapi32.NewProc("RegSetValueExW")
	procRegQueryValueEx = advapi32.NewProc("RegQueryValueExW")
	procRegCloseKey     = advapi32.NewProc("RegCloseKey")

	kernel32                   = syscall.NewLazyDLL("kernel32.dll")
	procGetConsoleWindow       = kernel32.NewProc("GetConsoleWindow")
	procGetConsoleProcessList  = kernel32.NewProc("GetConsoleProcessList")
	procSetConsoleOutputCP     = kernel32.NewProc("SetConsoleOutputCP")
)

const (
	hkeyCurrentUser = uintptr(0x80000001)
	keyQueryValue   = 0x0001
	keySetValue     = 0x0002
	regSZ           = 1
	regDWORD        = 4

	spiSetDeskWallpaper = 0x0014
	spifUpdateINIFile   = 0x0001
	spifSendChange      = 0x0002

	mbOK        = 0x00000000
	mbIconError = 0x00000010
)

func initConsole() {
	// Ensure UTF-8 output in Windows console so Chinese text renders properly.
	_, _, _ = procSetConsoleOutputCP.Call(65001)
}

func hasConsole() bool {
	hwnd, _, _ := procGetConsoleWindow.Call()
	return hwnd != 0
}

func shouldPauseOnExit() bool {
	if !hasConsole() {
		return false
	}
	var pids [4]uint32
	count, _, _ := procGetConsoleProcessList.Call(
		uintptr(unsafe.Pointer(&pids[0])),
		uintptr(len(pids)),
	)
	// When double-clicked from Explorer, this process is the sole owner of its console window (count == 1).
	return count == 1
}

func showErrorDialog(title, message string) {
	tPtr, err := syscall.UTF16PtrFromString(title)
	if err != nil {
		return
	}
	mPtr, err := syscall.UTF16PtrFromString(message)
	if err != nil {
		return
	}
	_, _, _ = procMessageBoxW.Call(
		0,
		uintptr(unsafe.Pointer(mPtr)),
		uintptr(unsafe.Pointer(tPtr)),
		uintptr(mbOK|mbIconError),
	)
}

func getWallpaperDir() string {
	if localAppData := os.Getenv("LOCALAPPDATA"); localAppData != "" {
		return filepath.Join(localAppData, "BingWallpaper")
	}
	if home, err := os.UserHomeDir(); err == nil && home != "" {
		return filepath.Join(home, "BingWallpaper")
	}
	return "BingWallpaper"
}

func regSetString(subKey, valueName, data string) error {
	subKeyPtr, err := syscall.UTF16PtrFromString(subKey)
	if err != nil {
		return err
	}
	var hKey uintptr
	r1, _, _ := procRegOpenKeyExW.Call(
		hkeyCurrentUser,
		uintptr(unsafe.Pointer(subKeyPtr)),
		0,
		uintptr(keySetValue),
		uintptr(unsafe.Pointer(&hKey)),
	)
	if r1 != 0 {
		return fmt.Errorf("RegOpenKeyExW(%s) 失败: 错误码 %d", subKey, r1)
	}
	defer procRegCloseKey.Call(hKey)

	valNamePtr, err := syscall.UTF16PtrFromString(valueName)
	if err != nil {
		return err
	}
	utf16Data, err := syscall.UTF16FromString(data)
	if err != nil {
		return err
	}
	cbData := uint32(len(utf16Data) * 2)
	r1, _, _ = procRegSetValueExW.Call(
		hKey,
		uintptr(unsafe.Pointer(valNamePtr)),
		0,
		uintptr(regSZ),
		uintptr(unsafe.Pointer(&utf16Data[0])),
		uintptr(cbData),
	)
	if r1 != 0 {
		return fmt.Errorf("RegSetValueExW(%s) 失败: 错误码 %d", valueName, r1)
	}
	return nil
}

func getSystemProxyURL() string {
	subKeyPtr, err := syscall.UTF16PtrFromString(`Software\Microsoft\Windows\CurrentVersion\Internet Settings`)
	if err != nil {
		return ""
	}
	var hKey uintptr
	r1, _, _ := procRegOpenKeyExW.Call(
		hkeyCurrentUser,
		uintptr(unsafe.Pointer(subKeyPtr)),
		0,
		uintptr(keyQueryValue),
		uintptr(unsafe.Pointer(&hKey)),
	)
	if r1 != 0 {
		return ""
	}
	defer procRegCloseKey.Call(hKey)

	// Check ProxyEnable (REG_DWORD)
	enableName, _ := syscall.UTF16PtrFromString("ProxyEnable")
	var valType uint32
	var enabled uint32
	dataLen := uint32(unsafe.Sizeof(enabled))
	r1, _, _ = procRegQueryValueEx.Call(
		hKey,
		uintptr(unsafe.Pointer(enableName)),
		0,
		uintptr(unsafe.Pointer(&valType)),
		uintptr(unsafe.Pointer(&enabled)),
		uintptr(unsafe.Pointer(&dataLen)),
	)
	if r1 != 0 || valType != regDWORD || enabled == 0 {
		return ""
	}

	// Read ProxyServer (REG_SZ)
	serverName, _ := syscall.UTF16PtrFromString("ProxyServer")
	var bufLen uint32
	r1, _, _ = procRegQueryValueEx.Call(
		hKey,
		uintptr(unsafe.Pointer(serverName)),
		0,
		uintptr(unsafe.Pointer(&valType)),
		0,
		uintptr(unsafe.Pointer(&bufLen)),
	)
	if r1 != 0 || valType != regSZ || bufLen == 0 || bufLen > 4096 {
		return ""
	}
	buf := make([]uint16, bufLen/2+1)
	r1, _, _ = procRegQueryValueEx.Call(
		hKey,
		uintptr(unsafe.Pointer(serverName)),
		0,
		uintptr(unsafe.Pointer(&valType)),
		uintptr(unsafe.Pointer(&buf[0])),
		uintptr(unsafe.Pointer(&bufLen)),
	)
	if r1 != 0 {
		return ""
	}
	return parseWindowsProxyServer(syscall.UTF16ToString(buf))
}

func regSetDWORD(subKey, valueName string, val uint32) error {
	subKeyPtr, err := syscall.UTF16PtrFromString(subKey)
	if err != nil {
		return err
	}
	var hKey uintptr
	r1, _, _ := procRegOpenKeyExW.Call(
		hkeyCurrentUser,
		uintptr(unsafe.Pointer(subKeyPtr)),
		0,
		uintptr(keySetValue),
		uintptr(unsafe.Pointer(&hKey)),
	)
	if r1 != 0 {
		return fmt.Errorf("RegOpenKeyExW(%s) 失败: 错误码 %d", subKey, r1)
	}
	defer procRegCloseKey.Call(hKey)

	valNamePtr, err := syscall.UTF16PtrFromString(valueName)
	if err != nil {
		return err
	}
	r1, _, _ = procRegSetValueExW.Call(
		hKey,
		uintptr(unsafe.Pointer(valNamePtr)),
		0,
		uintptr(regDWORD),
		uintptr(unsafe.Pointer(&val)),
		uintptr(unsafe.Sizeof(val)),
	)
	if r1 != 0 {
		return fmt.Errorf("RegSetValueExW(%s) 失败: 错误码 %d", valueName, r1)
	}
	return nil
}

func setDesktopWallpaper(absPath string) error {
	// Set WallpaperStyle = 10 (Fill), TileWallpaper = 0, and JPEGImportQuality = 100 (lossless 4K quality).
	_ = regSetString(`Control Panel\Desktop`, "WallpaperStyle", "10")
	_ = regSetString(`Control Panel\Desktop`, "TileWallpaper", "0")
	_ = regSetDWORD(`Control Panel\Desktop`, "JPEGImportQuality", 100)

	pathPtr, err := syscall.UTF16PtrFromString(absPath)
	if err != nil {
		return fmt.Errorf("壁纸路径转换失败: %w", err)
	}

	r1, _, callErr := procSystemParametersInfoW.Call(
		uintptr(spiSetDeskWallpaper),
		0,
		uintptr(unsafe.Pointer(pathPtr)),
		uintptr(spifUpdateINIFile|spifSendChange),
	)
	if r1 == 0 {
		return fmt.Errorf("SystemParametersInfoW 设置壁纸失败: %v", callErr)
	}
	return nil
}
