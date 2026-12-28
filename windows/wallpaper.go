package main

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"time"
)

const (
	defaultWallpaperURL = "https://bing.1949-10-01.top/?q=4k"
	defaultUserAgent    = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36"
	minImageBytes       = 10 * 1024       // 10 KB
	maxImageBytes       = 50 * 1024 * 1024 // 50 MB
)

func detectImageExt(data []byte) (string, error) {
	if len(data) < minImageBytes {
		return "", fmt.Errorf("下载内容过小 (%d 字节)，可能不是有效壁纸图片", len(data))
	}
	switch {
	case len(data) >= 3 && data[0] == 0xFF && data[1] == 0xD8 && data[2] == 0xFF:
		return ".jpg", nil
	case len(data) >= 8 && bytes.Equal(data[:8], []byte{0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A}):
		return ".png", nil
	case len(data) >= 2 && data[0] == 0x42 && data[1] == 0x4D:
		return ".bmp", nil
	default:
		snippet := string(data)
		if len(snippet) > 120 {
			snippet = snippet[:120]
		}
		snippet = strings.ReplaceAll(strings.ReplaceAll(snippet, "\r", " "), "\n", " ")
		return "", fmt.Errorf("下载内容不是有效的 JPG/PNG/BMP 图片 (开头内容: %q)", snippet)
	}
}

func downloadWallpaper(ctx context.Context, rawURL string, proxyRawURL string, logf func(string, ...any)) ([]byte, string, string, error) {
	transport := &http.Transport{
		Proxy:                 http.ProxyFromEnvironment,
		ForceAttemptHTTP2:     true,
		MaxIdleConns:          4,
		IdleConnTimeout:       30 * time.Second,
		TLSHandshakeTimeout:   15 * time.Second,
		ResponseHeaderTimeout: 30 * time.Second,
	}

	if proxyRawURL != "" {
		parsedProxy, err := url.Parse(proxyRawURL)
		if err == nil {
			transport.Proxy = http.ProxyURL(parsedProxy)
		}
	}

	var redirectedURL string
	client := &http.Client{
		Transport: transport,
		Timeout:   60 * time.Second,
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			if len(via) >= 10 {
				return errors.New("重定向次数过多 (超过 10 次)")
			}
			req.Header.Set("User-Agent", defaultUserAgent)
			redirectedURL = req.URL.String()
			if logf != nil {
				logf("检测到重定向 -> %s", redirectedURL)
			}
			return nil
		},
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodGet, rawURL, nil)
	if err != nil {
		return nil, "", "", fmt.Errorf("构造请求失败: %w", err)
	}
	req.Header.Set("User-Agent", defaultUserAgent)
	req.Header.Set("Accept", "image/avif,image/webp,image/apng,image/*,*/*;q=0.8")

	resp, err := client.Do(req)
	if err != nil {
		return nil, "", "", fmt.Errorf("网络请求失败: %w", err)
	}
	defer resp.Body.Close()

	finalURL := resp.Request.URL.String()
	if redirectedURL != "" {
		finalURL = redirectedURL
	}

	if resp.StatusCode != http.StatusOK {
		return nil, finalURL, "", fmt.Errorf("服务器返回异常状态码: HTTP %d (%s)", resp.StatusCode, finalURL)
	}

	data, err := io.ReadAll(io.LimitReader(resp.Body, maxImageBytes+1))
	if err != nil {
		return nil, finalURL, "", fmt.Errorf("读取图片数据失败: %w", err)
	}
	if len(data) > maxImageBytes {
		return nil, finalURL, "", fmt.Errorf("图片体积超过 50MB 限制")
	}

	ext, err := detectImageExt(data)
	if err != nil {
		return nil, finalURL, "", err
	}

	return data, finalURL, ext, nil
}

func saveAndApplyWallpaper(saveDir string, ext string, data []byte, applyFn func(string) error) (string, error) {
	if err := os.MkdirAll(saveDir, 0o755); err != nil {
		return "", fmt.Errorf("创建壁纸目录失败 (%s): %w", saveDir, err)
	}

	now := time.Now()
	baseName := fmt.Sprintf("bing_%s_%03d%s", now.Format("20060102_150405"), now.Nanosecond()/1e6, ext)
	fullPath := filepath.Join(saveDir, baseName)
	absPath, err := filepath.Abs(fullPath)
	if err != nil {
		absPath = fullPath
	}

	if err := os.WriteFile(absPath, data, 0o644); err != nil {
		return "", fmt.Errorf("写入壁纸文件失败 (%s): %w", absPath, err)
	}

	if err := applyFn(absPath); err != nil {
		_ = os.Remove(absPath)
		return "", err
	}

	// Clean up previous bing_* wallpaper files, keeping only the active one.
	entries, err := os.ReadDir(saveDir)
	if err == nil {
		for _, entry := range entries {
			if entry.IsDir() {
				continue
			}
			name := entry.Name()
			if strings.EqualFold(name, baseName) {
				continue
			}
			lower := strings.ToLower(name)
			if strings.HasPrefix(lower, "bing_") &&
				(strings.HasSuffix(lower, ".jpg") || strings.HasSuffix(lower, ".png") || strings.HasSuffix(lower, ".bmp")) {
				_ = os.Remove(filepath.Join(saveDir, name))
			}
		}
	}

	return absPath, nil
}

func parseWindowsProxyServer(raw string) string {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return ""
	}
	// Handle protocol-specific format like "http=127.0.0.1:7890;https=127.0.0.1:7890"
	if strings.Contains(raw, "=") {
		parts := strings.Split(raw, ";")
		var httpProxy, httpsProxy string
		for _, p := range parts {
			kv := strings.SplitN(strings.TrimSpace(p), "=", 2)
			if len(kv) != 2 {
				continue
			}
			k := strings.ToLower(strings.TrimSpace(kv[0]))
			v := strings.TrimSpace(kv[1])
			switch k {
			case "https":
				httpsProxy = v
			case "http":
				httpProxy = v
			}
		}
		if httpsProxy != "" {
			raw = httpsProxy
		} else if httpProxy != "" {
			raw = httpProxy
		} else {
			return ""
		}
	}
	if !strings.Contains(raw, "://") {
		raw = "http://" + raw
	}
	return raw
}
