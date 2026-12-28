package main

import (
	"context"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func makeFakeJPEG() []byte {
	buf := make([]byte, 20*1024)
	buf[0] = 0xFF
	buf[1] = 0xD8
	buf[2] = 0xFF
	buf[3] = 0xE0
	return buf
}

func TestDownloadWallpaper302Redirect(t *testing.T) {
	imgBytes := makeFakeJPEG()
	var imgServer *httptest.Server
	imgServer = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("User-Agent") == "" {
			t.Errorf("expected User-Agent header on redirected request")
		}
		w.Header().Set("Content-Type", "image/jpeg")
		_, _ = w.Write(imgBytes)
	}))
	defer imgServer.Close()

	redirectServer := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, imgServer.URL+"/OHR.Test_1920x1080.jpg", http.StatusFound)
	}))
	defer redirectServer.Close()

	data, finalURL, ext, err := downloadWallpaper(context.Background(), redirectServer.URL+"/bing.php", "", nil)
	if err != nil {
		t.Fatalf("downloadWallpaper failed: %v", err)
	}
	if ext != ".jpg" {
		t.Fatalf("expected .jpg, got %s", ext)
	}
	if !strings.HasSuffix(finalURL, "/OHR.Test_1920x1080.jpg") {
		t.Fatalf("unexpected finalURL: %s", finalURL)
	}
	if len(data) != len(imgBytes) {
		t.Fatalf("expected %d bytes, got %d", len(imgBytes), len(data))
	}
}

func TestDetectImageExtRejectsHTML(t *testing.T) {
	html := []byte("<html><body>" + strings.Repeat("error ", 3000) + "</body></html>")
	if _, err := detectImageExt(html); err == nil {
		t.Fatalf("expected HTML to be rejected")
	}
}

func TestSaveAndApplyWallpaperCleanup(t *testing.T) {
	tmpDir := t.TempDir()
	oldFile := filepath.Join(tmpDir, "bing_20250101_000000.jpg")
	keepFile := filepath.Join(tmpDir, "unrelated.jpg")
	if err := os.WriteFile(oldFile, []byte("old"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(keepFile, []byte("keep"), 0o644); err != nil {
		t.Fatal(err)
	}

	var appliedPath string
	savedPath, err := saveAndApplyWallpaper(tmpDir, ".jpg", makeFakeJPEG(), func(p string) error {
		appliedPath = p
		return nil
	})
	if err != nil {
		t.Fatalf("saveAndApplyWallpaper failed: %v", err)
	}
	if appliedPath != savedPath {
		t.Fatalf("appliedPath mismatch: %s vs %s", appliedPath, savedPath)
	}
	if _, err := os.Stat(savedPath); err != nil {
		t.Fatalf("new wallpaper missing: %v", err)
	}
	if _, err := os.Stat(oldFile); !os.IsNotExist(err) {
		t.Fatalf("old bing wallpaper should be deleted")
	}
	if _, err := os.Stat(keepFile); err != nil {
		t.Fatalf("unrelated file should be preserved")
	}
}

func TestParseWindowsProxyServer(t *testing.T) {
	cases := map[string]string{
		"127.0.0.1:7890":                             "http://127.0.0.1:7890",
		"http://127.0.0.1:7890":                      "http://127.0.0.1:7890",
		"http=127.0.0.1:1080;https=127.0.0.1:1081":   "http://127.0.0.1:1081",
		"http=127.0.0.1:1080;ftp=127.0.0.1:21":       "http://127.0.0.1:1080",
		"":                                           "",
	}
	for in, want := range cases {
		if got := parseWindowsProxyServer(in); got != want {
			t.Errorf("parseWindowsProxyServer(%q) = %q, want %q", in, got, want)
		}
	}
}

func TestLiveBingURL(t *testing.T) {
	data, finalURL, ext, err := downloadWallpaper(context.Background(), defaultWallpaperURL, "", nil)
	if err != nil {
		t.Fatalf("live download from %s failed: %v", defaultWallpaperURL, err)
	}
	if ext != ".jpg" && ext != ".png" {
		t.Fatalf("unexpected image ext: %s", ext)
	}
	if len(data) < minImageBytes {
		t.Fatalf("unexpected small image: %d bytes", len(data))
	}
	t.Logf("Live test OK: redirected to %s (%d bytes, %s)", finalURL, len(data), ext)
}
