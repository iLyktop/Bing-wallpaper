/**
 * bing-wallpaper-edge — Cloudflare Snippets / Workers 必应每日壁纸接口
 * 线上示例：https://bing.1949-10-01.top
 * 个人网站：https://www.iLyk.top
 * GitHub：https://github.com/iLyktop/bing-wallpaper-edge
 *
 * 特性：
 * - 浏览器直接访问 `/` 展示美观的壁纸预览与 API 文档页
 * - `<img>` / CSS / `curl` / 带 `?q=` 参数请求返回 HTTP 302 跳转至必应原图
 * - 支持 `?q=default|4k|phone|phone4k` 与 `?format=json`
 * - 支持 CORS、`ETag` / `304` 协商缓存与 `Cache-Control` 强缓存
 * - 单次请求仅 1 次 subrequest，兼容 Cloudflare Snippets 与 Workers
 */

const BING_API = 'https://cn.bing.com/HPImageArchive.aspx?format=js&idx=0&n=1&mkt=zh-CN';
const IMG_HOST = 'https://cn.bing.com';
const SITE_URL = 'https://www.iLyk.top';
const REPO_URL = 'https://github.com/iLyktop/bing-wallpaper-edge';
const EDGE_TTL = 600;
const BROWSER_TTL = 1800;

const SUFFIX_MAP = {
  default: '_1920x1080.jpg',
  '4k': '_UHD.jpg',
  phone: '_1080x1920.jpg',
  phone4k: '_UHD.jpg',
};

const CORS_HEADERS = {
  'Access-Control-Allow-Origin': '*',
  'Access-Control-Allow-Methods': 'GET, HEAD, OPTIONS',
  'Access-Control-Allow-Headers': 'Content-Type',
};

function isValidUrlBase(s) {
  return typeof s === 'string' && s.length > 0 && s.length < 200 && /^\/th\?id=[A-Za-z0-9._-]+$/.test(s);
}

function escapeHtml(s) {
  return String(s || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function makeEtag(str) {
  let h1 = 0xdeadbeef ^ str.length;
  let h2 = 0x41c6ce57 ^ str.length;
  for (let i = 0; i < str.length; i++) {
    const ch = str.charCodeAt(i);
    h1 = Math.imul(h1 ^ ch, 2654435761);
    h2 = Math.imul(h2 ^ ch, 1597334677);
  }
  h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
  h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
  return `"${(h2 >>> 0).toString(16)}${(h1 >>> 0).toString(16)}"`;
}

function etagMatches(request, etag) {
  const h = (request.headers.get('If-None-Match') || '').trim();
  if (!h) return false;
  if (h === '*') return true;
  return h.split(',').some((v) => v.trim().replace(/^W\//, '') === etag);
}

function isBrowserPageRequest(request, url) {
  if (url.pathname !== '/' && url.pathname !== '') return false;
  if (url.searchParams.has('q') || url.searchParams.has('format')) return false;
  const dest = (request.headers.get('Sec-Fetch-Dest') || '').toLowerCase();
  if (dest === 'document') return true;
  if (dest && dest !== 'document') return false;
  const accept = (request.headers.get('Accept') || '').toLowerCase();
  return accept.includes('text/html');
}

async function fetchBingMeta() {
  const resp = await fetch(BING_API, {
    headers: { 'User-Agent': 'Mozilla/5.0 (bing-wallpaper-edge)' },
    cf: { cacheEverything: true, cacheTtl: EDGE_TTL },
  });
  if (!resp.ok) throw new Error('Upstream HTTP ' + resp.status);
  const data = await resp.json();
  const img = data && Array.isArray(data.images) ? data.images[0] : null;
  const urlbase = img && typeof img.urlbase === 'string' ? img.urlbase : '';
  if (!isValidUrlBase(urlbase)) throw new Error('Invalid urlbase');
  const rawDate = String(img.startdate || '');
  const date = rawDate.length === 8
    ? `${rawDate.slice(0, 4)}-${rawDate.slice(4, 6)}-${rawDate.slice(6, 8)}`
    : rawDate;
  return {
    urlbase,
    title: String(img.title || '必应每日壁纸'),
    copyright: String(img.copyright || ''),
    date,
    urls: {
      default: IMG_HOST + urlbase + SUFFIX_MAP.default,
      '4k': IMG_HOST + urlbase + SUFFIX_MAP['4k'],
      phone: IMG_HOST + urlbase + SUFFIX_MAP.phone,
      phone4k: IMG_HOST + urlbase + SUFFIX_MAP.phone4k,
    },
  };
}

function renderPage(origin, meta) {
  const bg = escapeHtml(meta.urls.default);
  const bg4k = escapeHtml(meta.urls['4k']);
  const bgPhone = escapeHtml(meta.urls.phone);
  const title = escapeHtml(meta.title);
  const copyright = escapeHtml(meta.copyright);
  const date = escapeHtml(meta.date || '');
  const safeOrigin = escapeHtml(origin);

  const apis = [
    { label: '默认 1080P', badge: '302', desc: '桌面端高清壁纸（可省略 ?q=）', path: '/?q=default', full: `${origin}/?q=default` },
    { label: '4K 超清', badge: '302', desc: 'UHD 原图分辨率', path: '/?q=4k', full: `${origin}/?q=4k` },
    { label: '手机竖屏', badge: '302', desc: '1080×1920 竖屏裁剪版', path: '/?q=phone', full: `${origin}/?q=phone` },
    { label: '手机 4K', badge: '302', desc: 'UHD 原图直链', path: '/?q=phone4k', full: `${origin}/?q=phone4k` },
    { label: 'JSON 元数据', badge: 'JSON', desc: '包含标题、版权、日期与全部尺寸链接', path: '/?format=json', full: `${origin}/?format=json` },
  ];

  const apiRows = apis.map((item) => `
    <div class="api-item">
      <div class="api-meta">
        <div class="api-head">
          <span class="badge ${item.badge === 'JSON' ? 'badge-json' : ''}">${item.badge}</span>
          <strong>${escapeHtml(item.label)}</strong>
          <span class="api-desc">${escapeHtml(item.desc)}</span>
        </div>
        <code class="api-url">${escapeHtml(item.full)}</code>
      </div>
      <div class="api-actions">
        <a class="btn btn-ghost" href="${escapeHtml(item.path)}" target="_blank" rel="noopener">打开</a>
        <button class="btn btn-copy" type="button" data-copy="${escapeHtml(item.full)}">复制</button>
      </div>
    </div>`).join('');

  return `<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Bing Wallpaper API · 必应每日壁纸</title>
<meta name="description" content="基于 Cloudflare Snippets / Workers 的轻量必应每日壁纸 302 跳转接口">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{color-scheme:dark;--glass:rgba(16,18,24,.56);--glass-strong:rgba(20,23,30,.72);--border:rgba(255,255,255,.16);--text:rgba(255,255,255,.94);--muted:rgba(255,255,255,.68);--accent:#60a5fa}
body{min-height:100vh;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;color:var(--text);background:#0b0e14;display:flex;flex-direction:column;line-height:1.6;position:relative;overflow-x:hidden}
.bg-layer{position:fixed;inset:0;background:url('${bg}') center/cover no-repeat;z-index:-2;transform:scale(1.03);transition:background-image .35s ease}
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
      <div class="eyebrow"><span class="dot"></span>Cloudflare Edge · 302 Direct</div>
      <h1>Bing Wallpaper API</h1>
      <p class="subtitle">轻量、免维护的必应每日壁纸接口。浏览器直接打开看文档与预览，通过 <code>&lt;img&gt;</code>、CSS 或携带 <code>?q=</code> 参数请求时自动 HTTP 302 跳转至必应原图。</p>
      <div class="meta-box">
        <div class="meta-title">${title}${date ? ` · ${date}` : ''}</div>
        <div>${copyright}</div>
      </div>
    </div>
    <div class="preview-wrap">
      <img id="preview" src="${bg}" alt="${title}">
      <div class="preview-bar">
        <div class="seg" role="tablist" aria-label="分辨率预览">
          <button type="button" class="active" data-src="${bg}" data-dl="/?q=default">1080P</button>
          <button type="button" data-src="${bg4k}" data-dl="/?q=4k">4K UHD</button>
          <button type="button" data-src="${bgPhone}" data-dl="/?q=phone">竖屏</button>
        </div>
        <a class="btn" id="dl" href="/?q=default" target="_blank" rel="noopener">查看原图</a>
      </div>
    </div>
  </section>

  <section class="card">
    <div class="section-head">
      <h2>接口列表</h2>
      <span class="section-note">已开启 CORS / ETag / 浏览器强缓存</span>
    </div>
    <div class="api-list">${apiRows}</div>
    <div class="code-box">&lt;img src="${safeOrigin}" alt="Bing Daily Wallpaper"&gt;</div>
  </section>
</main>
<footer>
  <div>Powered by Cloudflare Snippets / Workers</div>
  <div class="footer-links">
    <a href="${SITE_URL}" target="_blank" rel="noopener">www.iLyk.top</a>
    <a href="${REPO_URL}" target="_blank" rel="noopener">GitHub</a>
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
</html>`;
}

export default {
  async fetch(request) {
    if (request.method === 'OPTIONS') {
      return new Response(null, { status: 204, headers: CORS_HEADERS });
    }
    if (request.method !== 'GET' && request.method !== 'HEAD') {
      return new Response('Method Not Allowed', { status: 405, headers: CORS_HEADERS });
    }

    const url = new URL(request.url);
    let meta;
    try {
      meta = await fetchBingMeta();
    } catch {
      return new Response('Failed to fetch Bing image.', {
        status: 502,
        headers: { ...CORS_HEADERS, 'Content-Type': 'text/plain; charset=utf-8', 'Cache-Control': 'no-store' },
      });
    }

    if (url.searchParams.get('format') === 'json') {
      const body = JSON.stringify(meta);
      const etag = makeEtag(body);
      const headers = {
        ...CORS_HEADERS,
        'Content-Type': 'application/json; charset=utf-8',
        'Cache-Control': `public, max-age=${EDGE_TTL}, s-maxage=${EDGE_TTL}`,
        ETag: etag,
      };
      if (etagMatches(request, etag)) return new Response(null, { status: 304, headers });
      return new Response(request.method === 'HEAD' ? null : body, { status: 200, headers });
    }

    if (isBrowserPageRequest(request, url)) {
      const html = renderPage(url.origin, meta);
      const etag = makeEtag(html);
      const headers = {
        ...CORS_HEADERS,
        'Content-Type': 'text/html; charset=utf-8',
        'Cache-Control': `public, max-age=${EDGE_TTL}, s-maxage=${EDGE_TTL}`,
        Vary: 'Accept, Sec-Fetch-Dest',
        ETag: etag,
      };
      if (etagMatches(request, etag)) return new Response(null, { status: 304, headers });
      return new Response(request.method === 'HEAD' ? null : html, { status: 200, headers });
    }

    const q = (url.searchParams.get('q') || '').trim().toLowerCase();
    const mode = Object.prototype.hasOwnProperty.call(SUFFIX_MAP, q) ? q : 'default';
    const imageUrl = meta.urls[mode];
    const etag = makeEtag(imageUrl);
    const headers = {
      ...CORS_HEADERS,
      Location: imageUrl,
      'Cache-Control': `public, max-age=${BROWSER_TTL}, s-maxage=${EDGE_TTL}`,
      Vary: 'Accept, Sec-Fetch-Dest',
      ETag: etag,
    };
    if (etagMatches(request, etag)) return new Response(null, { status: 304, headers });
    return new Response(null, { status: 302, headers });
  },
};
