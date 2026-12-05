self.addEventListener('install', () => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  const isRfiEndpoint = /\/rfi\.php$/i.test(url.pathname);

  if (isRfiEndpoint) {
    event.respondWith(
      fetch(
        new Request(request, {
          cache: 'no-store',
          credentials: 'same-origin',
          referrerPolicy: 'no-referrer'
        })
      ).catch(() =>
        new Response(
          JSON.stringify({
            success: false,
            error: 'Servizio rfi.php non raggiungibile'
          }),
          {
            status: 503,
            headers: {
              'Content-Type': 'application/json; charset=UTF-8',
              'Cache-Control': 'no-store'
            }
          }
        )
      )
    );
    return;
  }

  event.respondWith(
    fetch(new Request(request, { cache: 'no-store' })).catch(() => Response.error())
  );
});
