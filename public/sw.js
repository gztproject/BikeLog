// The service worker. It does one thing: without a connection it shows offline.html in place of the error of the browser.
// It keeps no page of BikeLog on the phone: they are about one person's vehicles, and an old one would show wrong figures.

// The start of the SHA-256 of offline.html, so that a phone fetches it again when it changes. A test compares them.
const VERSION = '31bba8122661';
const CACHE = `bikelog-offline-${VERSION}`;
const OFFLINE = new URL('offline.html', self.location).href;

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE);
        await cache.add(new Request(OFFLINE, { cache: 'reload' }));
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        for (const name of await caches.keys()) {
            if (name.startsWith('bikelog-offline-') && name !== CACHE) {
                await caches.delete(name);
            }
        }
        // The page is asked for while the worker is still starting, so the worker costs no time.
        await self.registration.navigationPreload?.enable();
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    // Only pages that are opened. A form is kept on the screen by assets/js/common/offline.js.
    if (event.request.mode !== 'navigate' || event.request.method !== 'GET') {
        return;
    }

    event.respondWith((async () => {
        try {
            return (await event.preloadResponse) || (await fetch(event.request));
        } catch (error) {
            return (await caches.match(OFFLINE)) || Response.error();
        }
    })());
});
