const offlinePage = `<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#284da6"><title>SEMAR - Koneksi jaringan</title>
<style>*{box-sizing:border-box}body{margin:0;background:#f5f7fc;color:#142843;font:16px system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;min-height:100vh;min-height:100dvh;display:grid;place-items:center;padding:24px}main{width:100%;max-width:420px;background:white;border-radius:24px;padding:32px 28px;text-align:center}.brand{font-size:26px;font-weight:850;color:#284da6;letter-spacing:1px}.symbol{display:grid;place-items:center;margin:28px auto 24px;width:84px;height:84px;border-radius:50%;background:#eaf0ff;color:#284da6}h1{font-size:24px;margin:0 0 12px}p{color:#647084;line-height:1.5;margin:0 0 24px}button{width:100%;min-height:48px;border:0;border-radius:24px;background:#284da6;color:white;font:inherit;font-weight:600;cursor:pointer}button:focus-visible{outline:3px solid #95b7ff;outline-offset:4px}</style></head>
<body><main><div class="brand" aria-label="SEMAR">SEMAR</div><div class="symbol" aria-hidden="true"><svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m3 3 18 18M2 8.5a16 16 0 0 1 3-2M8.5 5.3A16 16 0 0 1 22 8.5M5 12a11 11 0 0 1 3-1.6M12 10a11 11 0 0 1 7 2M8.5 15.5a6 6 0 0 1 7 0"/><circle cx="12" cy="19" r="1"/></svg></div><h1>Tidak ada koneksi</h1><p role="status">Periksa koneksi jaringan Anda.</p><button type="button" onclick="location.reload()">Coba lagi</button></main></body></html>`;

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));
self.addEventListener('message', (event) => {
  if (event.data?.type === 'SKIP_WAITING') event.waitUntil(self.skipWaiting());
  if (event.data?.type === 'CLAIM_CLIENTS') event.waitUntil(self.clients.claim());
});
self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.mode !== 'navigate' || url.origin !== self.location.origin || !['/', '/absen', '/absen/'].includes(url.pathname)) {
    return;
  }

  event.respondWith(fetch(event.request).catch(() => new Response(
    offlinePage,
    { status: 503, headers: { 'Content-Type': 'text/html; charset=UTF-8' } },
  )));
});
