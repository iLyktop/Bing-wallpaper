package main

import (
	"bufio"
	"context"
	"flag"
	"fmt"
	"os"
	"path/filepath"
	"time"
)

func appendLog(saveDir, line string) {
	if err := os.MkdirAll(saveDir, 0o755); err != nil {
		return
	}
	logPath := filepath.Join(saveDir, "bing_wallpaper.log")
	if info, err := os.Stat(logPath); err == nil && info.Size() > 256*1024 {
		_ = os.Remove(logPath)
	}
	f, err := os.OpenFile(logPath, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o644)
	if err != nil {
		return
	}
	defer f.Close()
	_, _ = fmt.Fprintf(f, "[%s] %s\n", time.Now().Format("2006-01-02 15:04:05"), line)
}

func main() {
	initConsole()

	targetURL := flag.String("url", defaultWallpaperURL, "壁纸接口 URL (支持 302 重定向)")
	silent := flag.Bool("silent", false, "静默运行（不暂停等待按键，不弹出错误框）")
	flag.Parse()

	saveDir := getWallpaperDir()
	consoleMode := hasConsole() && !*silent

	printf := func(format string, args ...any) {
		msg := fmt.Sprintf(format, args...)
		appendLog(saveDir, msg)
		if consoleMode {
			fmt.Println(msg)
		}
	}

	fail := func(err error) {
		msg := fmt.Sprintf("[失败] %v", err)
		appendLog(saveDir, msg)
		if consoleMode {
			fmt.Println()
			fmt.Println(msg)
			if shouldPauseOnExit() {
				fmt.Print("\n按回车键退出...")
				_, _ = bufio.NewReader(os.Stdin).ReadBytes('\n')
			}
		} else if !*silent && !hasConsole() {
			showErrorDialog("每日必应壁纸 - 运行失败", fmt.Sprintf("%v\n\n日志位置: %s", err, filepath.Join(saveDir, "bing_wallpaper.log")))
		}
		os.Exit(1)
	}

	if consoleMode {
		fmt.Println("============================================")
		fmt.Println("  Win10 每日必应壁纸自动更换 (EXE版)")
		fmt.Println("============================================")
		fmt.Println()
	}

	printf("[1/3] 正在请求壁纸接口: %s", *targetURL)
	ctx := context.Background()
	data, finalURL, ext, err := downloadWallpaper(ctx, *targetURL, "", func(format string, args ...any) {
		printf("      "+format, args...)
	})
	if err != nil {
		// If direct connection failed and a Windows system proxy is configured, retry through it.
		if sysProxy := getSystemProxyURL(); sysProxy != "" {
			printf("[提示] 直连失败 (%v)，检测到系统代理 %s，正在重试...", err, sysProxy)
			data, finalURL, ext, err = downloadWallpaper(ctx, *targetURL, sysProxy, func(format string, args ...any) {
				printf("      "+format, args...)
			})
		}
	}
	if err != nil {
		fail(err)
	}

	printf("[2/3] 下载成功 (%.1f KB, 格式 %s)，最终地址: %s", float64(len(data))/1024.0, ext, finalURL)
	printf("[3/3] 正在保存并调用 Windows API 设置桌面壁纸...")

	savedPath, err := saveAndApplyWallpaper(saveDir, ext, data, setDesktopWallpaper)
	if err != nil {
		fail(err)
	}

	printf("[成功] 桌面壁纸已更新！保存位置: %s", savedPath)

	if consoleMode && shouldPauseOnExit() {
		fmt.Print("\n按回车键退出...")
		_, _ = bufio.NewReader(os.Stdin).ReadBytes('\n')
	}
}
