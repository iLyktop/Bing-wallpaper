<?php
declare(strict_types=1);

/**
 * bing.php — 必应每日壁纸独立开源版（带前端预览页 + 302 跳转 + JSON 元数据 + 可选代理缓存）
 * 个人网站：https://www.iLyk.top
 * GitHub：https://github.com/iLyktop/Bing-wallpaper
 *
 * 特性：
 * - 单文件零依赖，上传到任意 PHP 服务器即可运行
 * - 浏览器直接访问展示美观的壁纸预览与 API 文档页
 * - <img> / CSS / curl / 携带 ?q= 参数请求时自动 HTTP 302 跳转至必应原图
 * - 支持 ?q=default|4k|phone|phone4k、?format=json、?proxy=1
 * - 内置原子文件缓存、失败退避重试、CORS、ETag / 304 与 Cache-Control 强缓存
 */

const BING_API_URL   = 'https://cn.bing.com/HPImageArchive.aspx?format=js&idx=0&n=1&mkt=zh-CN';
const BING_IMG_HOST  = 'https://cn.bing.com';
const SITE_URL       = 'https://www.iLyk.top';
const REPO_URL       = 'https://github.com/iLyktop/Bing-wallpaper';
const CACHE_TTL      = 600;       // 元数据缓存 10 分钟
const BROWSER_TTL    = 1800;      // 302 浏览器强缓存 30 分钟
const RETRY_AFTER    = 60;        // 上游失败时旧缓存续命 60 秒
const IMG_KEEP_SECS  = 3 * 86400; // proxy=1 模式下图片保留 3 天

$suffixMap = [
    'default' => '_1920x1080.jpg',
    '4k'      => '_UHD.jpg',
    'phone'   => '_1080x1920.jpg',
    'phone4k' => '_UHD.jpg',
];

function bing_cache_dir(): string {
    $candidates = [
        __DIR__ . '/cache',
        rtrim(sys_get_temp_dir(), '/\\') . '/bing_wallpaper_cache',
    ];
    foreach ($candidates as $dir) {
        if (is_dir($dir) && is_writable($dir)) return $dir;
        if (!file_exists($dir) && @mkdir($dir, 0755, true) && is_writable($dir)) return $dir;
    }
    return '';
}

function bing_http_get(string $url, int $timeout) {
    if (function_exists('curl_init')) {
        foreach ([true, false] as $verify) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (bing-wallpaper-php)',
            ]);
            $body = curl_exec($ch);
            $err  = curl_errno($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body !== false && $body !== '' && $code >= 200 && $code < 300) return $body;
            if (!in_array($err, [35, 51, 58, 59, 60, 77, 83], true)) break;
        }
    }
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => [
                'timeout'         => $timeout,
                'follow_location' => 1,
                'user_agent'      => 'Mozilla/5.0 (bing-wallpaper-php)',
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body !== false && $body !== '') return $body;
    }
    return false;
}

function bing_write_atomic(string $file, string $data): bool {
    $tmp = $file . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
    if (@file_put_contents($tmp, $data, LOCK_EX) === false) return false;
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function bing_valid_urlbase($s): bool {
    return is_string($s) && $s !== '' && strlen($s) < 200 && preg_match('#^/th\?id=[A-Za-z0-9._\-]+$#', $s) === 1;
}

function bing_etag_matches(string $etag): bool {
    $h = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) : '';
    if ($h === '') return false;
    if ($h === '*') return true;
    foreach (explode(',', $h) as $v) {
        $v = trim($v);
        if (strncmp($v, 'W/', 2) === 0) $v = substr($v, 2);
        if ($v === $etag) return true;
    }
    return false;
}

function bing_fail(string $msg = 'Failed to fetch Bing image.'): void {
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit($msg);
}

function bing_escape(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bing_current_base_url(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
        || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);
    $scheme = $https ? 'https' : 'http';
    $host   = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $uri    = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path   = (string)parse_url($uri, PHP_URL_PATH);
    if ($path === '' || $path === '/index.php') $path = '/';
    return $scheme . '://' . $host . rtrim($path, '/');
}

function bing_is_browser_page_request(): bool {
    if (isset($_GET['q']) || isset($_GET['format']) || (isset($_GET['proxy']) && $_GET['proxy'] !== '0')) {
        return false;
    }
    $dest = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')));
    if ($dest === 'document') return true;
    if ($dest !== '') return false;
    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    return strpos($accept, 'text/html') !== false;
}

function bing_load_meta(string $dir, array $suffixMap): ?array {
    $cacheFile = $dir !== '' ? $dir . '/bing_meta.json' : '';
    $meta = null;
    $fresh = false;

    if ($cacheFile !== '' && is_file($cacheFile)) {
        $raw = (string)@file_get_contents($cacheFile);
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && bing_valid_urlbase($decoded['urlbase'] ?? '')) {
            $meta = $decoded;
            $fresh = (time() - (int)@filemtime($cacheFile)) < CACHE_TTL;
        }
    }

    if (!$fresh) {
        $json = bing_http_get(BING_API_URL, 6);
        $data = $json !== false ? json_decode($json, true) : null;
        $img  = (is_array($data) && isset($data['images'][0]) && is_array($data['images'][0])) ? $data['images'][0] : null;
        $urlbase = $img && isset($img['urlbase']) ? (string)$img['urlbase'] : '';
        if (bing_valid_urlbase($urlbase)) {
            $rawDate = (string)($img['startdate'] ?? '');
            $date = strlen($rawDate) === 8
                ? substr($rawDate, 0, 4) . '-' . substr($rawDate, 4, 2) . '-' . substr($rawDate, 6, 2)
                : $rawDate;
            $urls = [];
            foreach ($suffixMap as $k => $suffix) {
                $urls[$k] = BING_IMG_HOST . $urlbase . $suffix;
            }
            $meta = [
                'urlbase'   => $urlbase,
                'title'     => (string)($img['title'] ?? '必应每日壁纸'),
                'copyright' => (string)($img['copyright'] ?? ''),
                'date'      => $date,
                'urls'      => $urls,
            ];
            if ($cacheFile !== '') {
                bing_write_atomic($cacheFile, (string)json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        } elseif ($meta !== null && $cacheFile !== '') {
            @touch($cacheFile, time() - CACHE_TTL + RETRY_AFTER);
        }
    }

    return $meta;
}

function bing_render_page(string $baseUrl, array $meta): string {
    $bg       = bing_escape((string)$meta['urls']['default']);
    $bg4k     = bing_escape((string)$meta['urls']['4k']);
    $bgPhone  = bing_escape((string)$meta['urls']['phone']);
    $title    = bing_escape((string)$meta['title']);
    $copy     = bing_escape((string)$meta['copyright']);
    $date     = bing_escape((string)($meta['date'] ?? ''));
    $safeBase = bing_escape($baseUrl);
    $sep      = (substr($baseUrl, -4) === '.php') ? '?' : '/?';

    $apis = [
        ['label' => '默认 1080P', 'badge' => '302',  'desc' => '桌面端高清壁纸（可省略 ?q=）',           'q' => '?q=default',     'full' => $baseUrl . $sep . 'q=default'],
        ['label' => '4K 超清',    'badge' => '302',  'desc' => 'UHD 原图分辨率',                         'q' => '?q=4k',          'full' => $baseUrl . $sep . 'q=4k'],
        ['label' => '手机竖屏',   'badge' => '302',  'desc' => '1080×1920 竖屏裁剪版',                   'q' => '?q=phone',       'full' => $baseUrl . $sep . 'q=phone'],
        ['label' => '手机 4K',    'badge' => '302',  'desc' => 'UHD 原图直链',                           'q' => '?q=phone4k',     'full' => $baseUrl . $sep . 'q=phone4k'],
        ['label' => '代理模式',   'badge' => 'IMG',  'desc' => '服务器本地缓存并直接输出图片流',         'q' => '?q=default&proxy=1', 'full' => $baseUrl . $sep . 'q=default&proxy=1'],
        ['label' => 'JSON 元数据','badge' => 'JSON', 'desc' => '包含标题、版权、日期与全部尺寸链接',     'q' => '?format=json',   'full' => $baseUrl . $sep . 'format=json'],
    ];

    $apiRows = '';
    foreach ($apis as $item) {
        $badgeClass = $item['badge'] === 'JSON' ? 'badge-json' : ($item['badge'] === 'IMG' ? 'badge-img' : '');
        $apiRows .= '
    <div class="api-item">
      <div class="api-meta">
        <div class="api-head">
          <span class="badge ' . $badgeClass . '">' . bing_escape($item['badge']) . '</span>
          <strong>' . bing_escape($item['label']) . '</strong>
          <span class="api-desc">' . bing_escape($item['desc']) . '</span>
        </div>
        <code class="api-url">' . bing_escape($item['full']) . '</code>
      </div>
      <div class="api-actions">
        <a class="btn btn-ghost" href="' . bing_escape($item['q']) . '" target="_blank" rel="noopener">打开</a>
        <button class="btn btn-copy" type="button" data-copy="' . bing_escape($item['full']) . '">复制</button>
      </div>
    </div>';
    }

    $dateSuffix = $date !== '' ? ' · ' . $date : '';
    $siteUrl = bing_escape(SITE_URL);
    $repoUrl = bing_escape(REPO_URL);

    return <<<HTML
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Bing Wallpaper API · 必应每日壁纸</title>
<meta name="description" content="单文件 PHP 必应每日壁纸接口，支持 302 跳转、本地代理缓存与前端预览">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{color-scheme:dark;--glass:rgba(16,18,24,.56);--glass-strong:rgba(20,23,30,.72);--border:rgba(255,255,255,.16);--text:rgba(255,255,255,.94);--muted:rgba(255,255,255,.68)}
body{min-height:100vh;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;color:var(--text);background:#0b0e14;display:flex;flex-direction:column;line-height:1.6;position:relative;overflow-x:hidden}
.bg-layer{position:fixed;inset:0;background:url('{$bg}') center/cover no-repeat;z-index:-2;transform:scale(1.03);transition:background-image .35s ease}
.bg-scrim{position:fixed;inset:0;background:linear-gradient(180deg,rgba(8,10,16,.48) 0%,rgba(8,10,16,.66) 55%,rgba(8,10,16,.86) 100%);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);z-index:-1}
main{width:min(960px,100%);margin:0 auto;padding:40px 20px 28px;flex:1;display:flex;flex-direction:column;gap:20px}
.card{background:var(--glass);border:1px solid var(--border);border-radius:22px;padding:24px;backdrop-filter:blur(22px) saturate(150%);-webkit-backdrop-filter:blur(22px) saturate(150%);box-shadow:0 20px 50px rgba(0,0,0,.32)}
.hero{display:grid;grid-template-columns:1.15fr .85fr;gap:24px;align-items:center}
.eyebrow{display:inline-flex;align-items:center;gap:8px;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);padding:4px 12px;border:1px solid var(--border);border-radius:999px;background:rgba(255,255,255,.06);margin-bottom:14px}
.dot{width:7px;height:7px;border-radius:50%;background:#34d399;box-shadow:0 0 10px #34d399}
h1{font-size:clamp(26px,4vw,38px);font-weight:700;letter-spacing:-.02em;line-height:1.18;margin-bottom:10px}
.subtitle{color:var(--muted);font-size:14px;margin-bottom:18px}
.meta-box{font-size:13px;color:rgba(255,255,255,.82);padding:12px 14px;border-radius:14px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1)}
.meta-title{font-weight:600;color:#fff;margin-bottom:2px}
.preview-wrap{position:relative;border-radius:16px;overflow:hidden;border:1px solid var(--border);background:rgba(0,0,0,.35);aspect-ratio:16/10}
.preview-wrap img{width:100%;height:100%;object-fit:cover;display:block;transition:opacity .25s ease}
.preview-bar{position:absolute;left:10px;right:10px;bottom:10px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}
.seg{display:inline-flex;background:rgba(10,12,18,.68);border:1px solid rgba(255,255,255,.16);border-radius:999px;padding:3px;backdrop-filter:blur(12px)}
.seg button{border:0;background:transparent;color:var(--muted);font-size:12px;padding:5px 10px;border-radius:999px;cursor:pointer;transition:.18s}
.seg button.active{background:rgba(255,255,255,.2);color:#fff}
.section-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap}
.section-head h2{font-size:17px;font-weight:600}
.section-note{font-size:12px;color:var(--muted)}
.api-list{display:flex;flex-direction:column;gap:10px}
.api-item{display:flex;justify-content:space-between;align-items:center;gap:14px;padding:13px 15px;border-radius:14px;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.1)}
.api-meta{min-width:0;flex:1}
.api-head{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;font-size:14px}
.api-desc{color:var(--muted);font-size:12px}
.api-url{display:block;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px;color:#bfdbfe;word-break:break-all}
.badge{font-size:11px;font-weight:600;padding:2px 7px;border-radius:6px;background:rgba(96,165,250,.22);color:#93c5fd;border:1px solid rgba(96,165,250,.35)}
.badge-json{background:rgba(52,211,153,.2);color:#6ee7b7;border-color:rgba(52,211,153,.35)}
.badge-img{background:rgba(251,191,36,.2);color:#fcd34d;border-color:rgba(251,191,36,.35)}
.api-actions{display:flex;gap:8px;flex-shrink:0}
.btn{appearance:none;border:1px solid var(--border);background:rgba(255,255,255,.1);color:#fff;font-size:12px;font-weight:500;padding:7px 12px;border-radius:10px;cursor:pointer;text-decoration:none;transition:.16s;white-space:nowrap}
.btn:hover{background:rgba(255,255,255,.2)}
.btn-ghost{background:rgba(255,255,255,.04);color:rgba(255,255,255,.88)}
.code-box{position:relative;margin-top:14px;padding:12px 14px;border-radius:14px;background:var(--glass-strong);border:1px solid rgba(255,255,255,.1);font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px;color:#e2e8f0;overflow-x:auto}
footer{width:min(960px,100%);margin:0 auto;padding:10px 20px 28px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;font-size:13px;color:var(--muted)}
footer a{color:#e2e8f0;text-decoration:none;border-bottom:1px solid rgba(255,255,255,.25);padding-bottom:1px;transition:.16s}
footer a:hover{color:#fff;border-bottom-color:#fff}
.footer-links{display:flex;gap:16px;align-items:center;flex-wrap:wrap}
@media(max-width:740px){.hero{grid-template-columns:1fr}.api-item{flex-direction:column;align-items:stretch}.api-actions{justify-content:flex-end}}
</style>
</head>
<body>
<div class="bg-layer" id="bg"></div>
<div class="bg-scrim"></div>
<main>
  <section class="card hero">
    <div>
      <div class="eyebrow"><span class="dot"></span>PHP Standalone · 302 &amp; Proxy</div>
      <h1>Bing Wallpaper API</h1>
      <p class="subtitle">单文件零依赖的必应每日壁纸接口。浏览器直接打开看文档与预览，通过 <code>&lt;img&gt;</code>、CSS 或携带 <code>?q=</code> 参数请求时自动 HTTP 302 跳转至必应原图。</p>
      <div class="meta-box">
        <div class="meta-title">{$title}{$dateSuffix}</div>
        <div>{$copy}</div>
      </div>
    </div>
    <div class="preview-wrap">
      <img id="preview" src="{$bg}" alt="{$title}">
      <div class="preview-bar">
        <div class="seg" role="tablist" aria-label="分辨率预览">
          <button type="button" class="active" data-src="{$bg}" data-dl="?q=default">1080P</button>
          <button type="button" data-src="{$bg4k}" data-dl="?q=4k">4K UHD</button>
          <button type="button" data-src="{$bgPhone}" data-dl="?q=phone">竖屏</button>
        </div>
        <a class="btn" id="dl" href="?q=default" target="_blank" rel="noopener">查看原图</a>
      </div>
    </div>
  </section>

  <section class="card">
    <div class="section-head">
      <h2>接口列表</h2>
      <span class="section-note">已开启 CORS / ETag / 本地原子缓存</span>
    </div>
    <div class="api-list">{$apiRows}</div>
    <div class="code-box">&lt;img src="{$safeBase}" alt="Bing Daily Wallpaper"&gt;</div>
  </section>
</main>
<footer>
  <div>Powered by Bing Wallpaper PHP</div>
  <div class="footer-links">
    <a href="{$siteUrl}" target="_blank" rel="noopener">www.iLyk.top</a>
    <a href="{$repoUrl}" target="_blank" rel="noopener">GitHub</a>
  </div>
</footer>
<script>
const preview=document.getElementById('preview'),dl=document.getElementById('dl');
document.querySelectorAll('.seg button').forEach(b=>b.addEventListener('click',()=>{
  document.querySelectorAll('.seg button').forEach(x=>x.classList.remove('active'));
  b.classList.add('active');
  preview.src=b.dataset.src;
  dl.href=b.dataset.dl;
}));
document.querySelectorAll('[data-copy]').forEach(btn=>btn.addEventListener('click',async()=>{
  const raw=btn.dataset.copy,old=btn.textContent;
  try{await navigator.clipboard.writeText(raw);btn.textContent='已复制';}
  catch{btn.textContent='复制失败';}
  setTimeout(()=>btn.textContent=old,1200);
}));
</script>
</body>
</html>
HTML;
}

// ── 主流程 ───────────────────────────────────────────────────────────────

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    exit('Method Not Allowed');
}

$dir  = bing_cache_dir();
$meta = bing_load_meta($dir, $suffixMap);
if ($meta === null) bing_fail();

// 1. JSON 元数据模式
if (isset($_GET['format']) && strtolower(trim((string)$_GET['format'])) === 'json') {
    $body = (string)json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $etag = '"' . md5($body) . '"';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=' . CACHE_TTL . ', stale-while-revalidate=' . CACHE_TTL);
    header('ETag: ' . $etag);
    if (bing_etag_matches($etag)) {
        http_response_code(304);
        exit;
    }
    if ($method !== 'HEAD') echo $body;
    exit;
}

// 2. 浏览器直接访问展示前端页
if (bing_is_browser_page_request()) {
    $html = bing_render_page(bing_current_base_url(), $meta);
    $etag = '"' . md5($html) . '"';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: public, max-age=' . CACHE_TTL . ', stale-while-revalidate=' . CACHE_TTL);
    header('Vary: Accept, Sec-Fetch-Dest');
    header('ETag: ' . $etag);
    if (bing_etag_matches($etag)) {
        http_response_code(304);
        exit;
    }
    if ($method !== 'HEAD') echo $html;
    exit;
}

// 3. 图片 302 跳转或代理模式
$q     = strtolower(trim((string)($_GET['q'] ?? '')));
$mode  = array_key_exists($q, $suffixMap) ? $q : 'default';
$proxy = isset($_GET['proxy']) && $_GET['proxy'] !== '0';

$imageUrl = (string)$meta['urls'][$mode];
$etag     = '"' . md5($imageUrl . '|' . ($proxy ? 'proxy' : 'redirect')) . '"';
header('ETag: ' . $etag);
header('Vary: Accept, Sec-Fetch-Dest');
header('Cache-Control: public, max-age=' . BROWSER_TTL . ', stale-while-revalidate=' . CACHE_TTL);
if (bing_etag_matches($etag)) {
    http_response_code(304);
    exit;
}

if ($proxy) {
    if ($dir === '') bing_fail('Cache directory is not writable.');
    $imgFile = $dir . '/bing_img_' . md5($imageUrl) . '.jpg';
    if (!is_file($imgFile) || filesize($imgFile) < 2048) {
        $bytes = bing_http_get($imageUrl, 20);
        if ($bytes !== false && strlen($bytes) > 2048 && @getimagesizefromstring($bytes) !== false) {
            bing_write_atomic($imgFile, $bytes);
            foreach ((array)glob($dir . '/bing_img_*.jpg') as $old) {
                if ($old !== $imgFile && (time() - (int)@filemtime($old)) > IMG_KEEP_SECS) {
                    @unlink($old);
                }
            }
        }
    }
    $info = is_file($imgFile) ? @getimagesize($imgFile) : false;
    if ($info === false) bing_fail();
    header('Content-Type: ' . $info['mime']);
    header('Content-Length: ' . filesize($imgFile));
    if ($method !== 'HEAD') readfile($imgFile);
    exit;
}

header('Location: ' . $imageUrl, true, 302);
exit;