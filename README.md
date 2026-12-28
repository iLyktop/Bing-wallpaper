# Bing Wallpaper Edge

基于 **Cloudflare Snippets / Workers** 的轻量必应每日壁纸接口，零服务器压力，开箱即用。同时提供 **Windows 一键自动更换 4K 壁纸版**（EXE / 静默 EXE / BAT）。

- **在线体验**：<https://bing.1949-10-01.top>
- **Windows 壁纸版下载**：[GitHub Releases](https://github.com/iLyktop/bing-wallpaper-edge/releases/latest)
- **个人网站**：<https://www.iLyk.top>
- **GitHub**：<https://github.com/iLyktop/bing-wallpaper-edge>

## 特性

- **智能分流**：浏览器直接访问 `/` 时展示美观的壁纸预览与 API 文档页；`<img>`、CSS 背景、`curl` 或携带 `?q=` 参数请求时直接返回 **HTTP 302** 跳转至必应原图。
- **多尺寸支持**：`default`（1080P）、`4k`（UHD）、`phone`（1080×1920）、`phone4k`（UHD），并支持 `?format=json` 获取当日元数据。
- **低开销缓存**：单次请求最多 1 次 subrequest，自带 `Cache-Control` 强缓存、`ETag` / `304` 协商缓存与 CORS 响应头（`Access-Control-Allow-Origin: *`）。
- **无代理、轻量化**：所有图片均 302 直跳必应 CDN，单个文件即可部署在 Cloudflare Snippets 或 Workers。
- **Windows 4K 换壁纸客户端**：零依赖原生 Go 程序与纯 BAT 脚本，自动拉取 4K 原图、支持 302 跳转、自动回退系统代理、设置 `JPEGImportQuality=100` 无损壁纸质量，并自动清理旧壁纸缓存。

## 接口说明

| 用途 | 接口地址 | 返回形式 |
| :--- | :--- | :--- |
| 智能默认（推荐） | `https://bing.1949-10-01.top` | 浏览器访问显示预览页；`<img>` / CSS / 代码调用 302 跳转 1080P |
| 桌面 1080P | `https://bing.1949-10-01.top/?q=default` | 302 跳转 `1920×1080` |
| 4K 超清原图 | `https://bing.1949-10-01.top/?q=4k` | 302 跳转 `UHD` |
| 手机竖屏 | `https://bing.1949-10-01.top/?q=phone` | 302 跳转 `1080×1920` |
| 手机 4K | `https://bing.1949-10-01.top/?q=phone4k` | 302 跳转 `UHD` |
| JSON 元数据 | `https://bing.1949-10-01.top/?format=json` | 返回 `title`、`copyright`、`date` 及全部尺寸直链 |

### 常用嵌入写法

```html
<!-- HTML 图片 -->
<img src="https://bing.1949-10-01.top" alt="Bing Daily Wallpaper">

<!-- Canvas 跨域加载 -->
<img src="https://bing.1949-10-01.top/?q=4k" crossorigin="anonymous">
```

```css
/* CSS 背景 */
body {
  background: url("https://bing.1949-10-01.top/?q=4k") center/cover no-repeat;
}
```

```js
// JS 获取元数据与直链
const data = await fetch('https://bing.1949-10-01.top/?format=json').then(r => r.json());
console.log(data.title, data.urls['4k']);
```

## Windows 换壁纸版

所有客户端默认请求 **`https://bing.1949-10-01.top/?q=4k`**，直接前往 [GitHub Releases](https://github.com/iLyktop/bing-wallpaper-edge/releases/latest) 下载：

| 文件 | 说明 |
| :--- | :--- |
| `BingWallpaper.exe` | 带控制台输出版，双击即更换 4K 桌面壁纸并显示进度 |
| `BingWallpaper_Silent.exe` | 无黑框静默版，适合加入 **任务计划程序** 每日自动换壁纸 |
| `bing_wallpaper.bat` | 纯批处理脚本版（优先 `curl.exe`，失败自动回退 PowerShell） |
| `bing-wallpaper-4k-win.zip` | 以上全部文件打包 |

### 使用说明

- **一键更换**：双击运行 `BingWallpaper.exe` 或 `bing_wallpaper.bat`。
- **静默自动运行**：在 Windows「任务计划程序」中新建任务，操作选择 `BingWallpaper_Silent.exe`（或 `BingWallpaper.exe -silent` / `bing_wallpaper.bat /silent`），触发器设为每天或登录时执行。
- **自定义接口地址**：`BingWallpaper.exe -url "https://bing.1949-10-01.top/?q=default"`
- **缓存与日志目录**：`%LOCALAPPDATA%\BingWallpaper\`（每次更新仅保留当前壁纸文件，日志为 `bing_wallpaper.log`）。

### 自行编译（Go）

```bash
cd windows
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags="-s -w" -o BingWallpaper.exe .
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags="-s -w -H=windowsgui" -o BingWallpaper_Silent.exe .
```

## 边缘接口部署方式

### 方式一：Cloudflare Snippets（Pro+ / 保留旧权限的域名，无限次免费）

1. 在 Cloudflare 域名后台添加一条**开启小黄云代理（Proxied）**的 DNS 记录（如 `bing.example.com`）。
2. 进入 **Rules → Snippets → Create snippet**，将 [`snippet.js`](./snippet.js) 的内容完整粘贴进去。
3. 匹配规则（Expression）填写：
   ```text
   (http.host eq "bing.example.com")
   ```
4. 保存并部署即可。

### 方式二：Cloudflare Workers（所有 Free 账号通用）

1. 进入 Cloudflare **Workers & Pages → Create Worker**。
2. 将 [`snippet.js`](./snippet.js) 内容粘贴部署，并绑定自定义域名或直接使用 `workers.dev` 地址。
3. 免费版每日提供 10 万次调用额度，配合默认 `Cache-Control` 强缓存（30 分钟），个人及中小型项目完全够用。

## 目录结构

```text
bing-wallpaper-edge/
├── snippet.js              # Cloudflare Snippets / Workers 源码
├── windows/                # Windows 4K 换壁纸客户端源码与批处理脚本
│   ├── bing_wallpaper.bat
│   ├── go.mod
│   ├── main.go
│   ├── platform_other.go
│   ├── platform_windows.go
│   ├── wallpaper.go
│   └── wallpaper_test.go
├── README.md
└── LICENSE
```

## 开源协议

[MIT License](./LICENSE)
