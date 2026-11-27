// ZaquiTV Web - service worker (v1)
// Deliberately network-only: it exists so Android Chrome can offer
// "Install app". It caches NOTHING, so the page, API and player can
// never go stale because of it.
self.addEventListener('install', (event) => {
  self.skipWaiting();
});
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});
self.addEventListener('fetch', (event) => {
  event.respondWith(fetch(event.request));
});
