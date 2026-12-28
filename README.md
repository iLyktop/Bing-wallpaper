# Bing-wallpaper

轻量、零依赖的**必应每日壁纸**开源方案，支持 **Cloudflare Workers**、**Cloudflare Pages**、**PHP 独立部署**，并附带 **Windows 4K 一键自动换壁纸版**（EXE / 静默 EXE / BAT）。

- **在线体验**：<https://bing.1949-10-01.top>
- **Windows 壁纸版下载**：[GitHub Releases](https://github.com/iLyktop/Bing-wallpaper/releases/latest)
- **个人网站**：<https://www.iLyk.top>
- **GitHub**：<https://github.com/iLyktop/Bing-wallpaper>

## 特性

- **智能分流**：浏览器直接访问 `/` 时展示美观的壁纸预览与 API 文档页；`<img>`、CSS 背景、`curl` 或携带 `?q=` 参数请求时直接返回 **HTTP 302** 跳转至必应原图。
- **多尺寸支持**：`default`（1080P）、`4k`（UHD）、`phone`（1080×1920）、`phone4k`（UHD），并支持 `?format=json` 获取当日元数据。
- **多种部署形态**：提供 Cloudflare Workers（[`worker.js`](./worker.js)）、Cloudflare Pages（[`_worker.js`](./_worker.js)）以及单文件 PHP 独立版（[`bing.php`](./bing.php)，额外支持 `?proxy=1` 本地缓存代理模式）。
- **低开销缓存**：自带 `Cache-Control` 强缓存、`ETag` / `304` 协商缓存与 CORS 响应头（`Access-Control-Allow-Origin: *`）。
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

> 若使用 PHP 独立版 [`bing.php`](./bing.php)，还支持追加 `&proxy=1` 由服务器缓存并直接输出图片流。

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

所有客户端默认请求 **`https://bing.1949-10-01.top/?q=4k`**，直接前往 [GitHub Releases](https://github.com/iLyktop/Bing-wallpaper/releases/latest) 下载：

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

## 部署方式

### 方式一：Cloudflare Workers（推荐，Free 账号通用）

1. 登录 Cloudflare 控制台，进入 **Workers & Pages → Create → Create Worker**。
2. 点击 **Edit code**，将 [`worker.js`](./worker.js) 的完整内容粘贴覆盖并部署。
3. 可绑定自己的自定义域名，或直接使用生成的 `*.workers.dev` 地址。
4. 免费版每日提供 10 万次请求额度，配合默认 `Cache-Control` 强缓存（30 分钟），个人及中小型项目完全够用。

### 方式二：Cloudflare Pages（Advanced Mode，Free 账号通用）

1. 将本仓库导入或连接至 **Workers & Pages → Create → Pages → Connect to Git**（也可直接上传包含 `_worker.js` 的目录）。
2. 构建设置中**无需填写构建命令**，输出目录保持根目录（`.`）即可。
3. Cloudflare Pages 会自动识别根目录下的 [`_worker.js`](./_worker.js) 并启用高级模式运行。
4. 部署完成后绑定自定义域名即可访问。

### 方式三：PHP 独立部署（自有服务器 / 虚拟主机）

1. 将 [`bing.php`](./bing.php) 上传至任意支持 PHP 7.4+（建议开启 `cURL` 或 `allow_url_fopen`）的网站目录。
2. 直接访问 `https://your-domain.com/bing.php` 即可看到预览页与文档。
3. 支持原子文件缓存（自动使用 `./cache` 或系统临时目录）与 `?proxy=1` 图片代理缓存模式。

## 目录结构

```text
Bing-wallpaper/
├── worker.js               # Cloudflare Workers 部署入口
├── _worker.js              # Cloudflare Pages (Advanced Mode) 部署入口
├── bing.php                # PHP 单文件独立版（支持 ?proxy=1 本地缓存）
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
