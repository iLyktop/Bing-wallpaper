//go:build !windows

package main

import (
	"fmt"
	"os"
	"path/filepath"
)

func initConsole() {}

func hasConsole() bool {
	return true
}

func shouldPauseOnExit() bool {
	return false
}

func showErrorDialog(title, message string) {}

func getWallpaperDir() string {
	return filepath.Join(os.TempDir(), "BingWallpaper")
}

func getSystemProxyURL() string {
	return ""
}

func setDesktopWallpaper(absPath string) error {
	return fmt.Errorf("setDesktopWallpaper 仅支持 Windows 系统 (路径: %s)", absPath)
}
