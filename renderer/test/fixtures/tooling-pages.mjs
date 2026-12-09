// The fixture pages of the web tooling (page snapshot, asset list and saves, click downloads), served by
// test/integration/fixtures.mjs under fixtures.test. Static: the bytes are built here.
import { solidPng } from './logo-pictures.mjs';

/** A small PDF (only its header matters to the tests). */
export const PRICE_LIST_PDF = Buffer.from('%PDF-1.4\n% fixture price list\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF\n', 'latin1');
/** Larger than the download cap the test asks for (4,096 bytes). */
export const LARGE_DOWNLOAD = Buffer.alloc(200_000, 7);
export const PHOTO_SMALL = solidPng(400, 200, [0x20, 0x40, 0x60]);
export const PHOTO_LARGE = solidPng(1600, 800, [0x20, 0x40, 0x60]);
export const BANNER = solidPng(600, 100, [0xe4, 0x57, 0x2e]);

const TOOLING_CSS = `
@font-face { font-family: "Tooling Sans"; src: url("/tooling/tooling-sans.woff2") format("woff2"); }
body { margin: 0; font-family: "Tooling Sans", sans-serif; }
.banner { width: 600px; height: 100px; background-image: url("/tooling/banner.png"); }
.brand-mark { width: 120px; height: 30px; }
.brand-mark .mark { fill: var(--brand, #0a7d5c); }
`;

const TOOLING_HTML = `<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Werkzeugseite</title>
<link rel="stylesheet" href="/tooling/site.css"><script src="/tooling/app.js"></script></head><body>
<header><a href="/" aria-label="Start"><svg class="brand-mark" viewBox="0 0 120 30" role="img" aria-label="Marke"><rect class="mark" width="120" height="30"/></svg></a></header>
<main><h1>Werkzeuge</h1>
<picture><source srcset="/tooling/photo-1600.png 1600w"><img src="/tooling/photo-400.png" alt="Foto" width="400" height="200"></picture>
<div class="banner" role="img" aria-label="Banner"></div>
<p>Unsere <a href="/tooling/preisliste.pdf">Preisliste</a> als PDF.</p>
<button id="download-pdf" type="button" onclick="location.href='/tooling/download/preisliste.pdf'">Preisliste herunterladen</button>
<button id="download-large" type="button" onclick="location.href='/tooling/download/gross.bin'">Große Datei</button>
<p id="menu">lädt</p>
<script>fetch('/tooling/menu.json').then(response => response.json()).then(menu => { document.getElementById('menu').textContent = menu.title; });</script>
</main></body></html>`;

// a download behind a waiting page: the button loads a waiting page into an iframe whose script starts the download
// 3 s later; a button that opens a PDF the browser shows; a waiting page that never downloads (it names the file)
const DELAYED_HTML = `<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Verzögerte Downloads</title></head><body>
<main><h1>Downloads</h1>
<button type="button" onclick="const frame = document.createElement('iframe'); frame.src = '/tooling/waiting-frame'; frame.width = 400; frame.height = 120; document.body.appendChild(frame)">Warteseite herunterladen</button>
<button type="button" onclick="location.href='/tooling/preisliste.pdf'">PDF öffnen</button>
<button type="button" onclick="const frame = document.createElement('iframe'); frame.src = '/tooling/waiting-never'; frame.width = 400; frame.height = 120; document.body.appendChild(frame)">Warteseite ohne Download</button>
</main></body></html>`;
const WAITING_FRAME_HTML = `<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Download redirect</title></head><body>
<p>Downloading…, please wait</p>
<script>setTimeout(() => { location.href = '/tooling/download/preisliste.pdf'; }, 3000);</script>
</body></html>`;
const WAITING_NEVER_HTML = `<!doctype html><html lang="de"><head><meta charset="utf-8"><title>Download redirect</title></head><body>
<p>Downloading…, please wait. If nothing happens, use the <a href="/tooling/files/bericht.pdf">direct link</a>.</p>
</body></html>`;

/** The pages by path (fixtures.test). */
export const TOOLING_PAGES = {
  '/tooling': () => TOOLING_HTML,
  '/tooling/site.css': () => ({ type: 'text/css', body: TOOLING_CSS }),
  // large enough to be left out of a snapshot with a small cap (scripts come after pictures and fonts)
  '/tooling/app.js': () => ({ type: 'text/javascript', body: `window.toolingLoaded = true;\n/* ${'padding '.repeat(50_000)} */` }),
  '/tooling/menu.json': () => ({ type: 'application/json', body: JSON.stringify({ title: 'Mittagsmenü' }) }),
  '/tooling/tooling-sans.woff2': () => ({ type: 'font/woff2', body: Buffer.from('wOF2-not-a-real-font') }),
  '/tooling/photo-400.png': () => ({ type: 'image/png', body: PHOTO_SMALL }),
  '/tooling/photo-1600.png': () => ({ type: 'image/png', body: PHOTO_LARGE }),
  '/tooling/banner.png': () => ({ type: 'image/png', body: BANNER }),
  '/tooling/preisliste.pdf': () => ({ type: 'application/pdf', body: PRICE_LIST_PDF }),
  '/tooling/download/preisliste.pdf': () => ({ type: 'application/pdf', body: PRICE_LIST_PDF, headers: { 'Content-Disposition': 'attachment; filename="preisliste.pdf"' } }),
  '/tooling/delayed': () => DELAYED_HTML,
  '/tooling/waiting-frame': () => WAITING_FRAME_HTML,
  '/tooling/waiting-never': () => WAITING_NEVER_HTML,
  '/tooling/files/bericht.pdf': () => ({ type: 'application/pdf', body: PRICE_LIST_PDF }),
  '/tooling/download/gross.bin': () => ({ type: 'application/octet-stream', body: LARGE_DOWNLOAD, headers: { 'Content-Disposition': 'attachment; filename="gross.bin"' } }),
};
