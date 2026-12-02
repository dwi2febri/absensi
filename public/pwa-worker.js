self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.mode !== 'navigate' || url.origin !== self.location.origin || url.pathname !== '/') {
    return;
  }

  event.respondWith(fetch(event.request).catch(() => new Response(
    '<!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Ruang Hadir</title><main><h1>Ruang Hadir</h1><p>Silakan periksa koneksi internet Anda, lalu muat ulang halaman.</p></main></html>',
    { status: 503, headers: { 'Content-Type': 'text/html; charset=UTF-8' } },
  )));
});
