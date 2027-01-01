// EgHub — service worker of the dashboard. Static files (build, fonts, icons) from a cache, and one page only kept for
// when the internet drops: the POS cashier screen (/pos), saved by the POS page itself while online so the cashier
// can keep selling offline (pos-offline.js). Every other page, the order board and the reports always come live from
// the server; nothing of them is ever cached here.
const CACHE = 'egmenu-dashboard-v2';
const POS_SHELL = 'egmenu-pos-shell-v1';
const STATIC = /\.(?:css|js|mjs|woff2?|ttf|otf|png|jpe?g|webp|gif|svg|ico)(?:\?.*)?$/i;

self.addEventListener('install', (event) => {
    event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k.startsWith('egmenu-dashboard-') && k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

// the POS page: live when the server answers in time, else the copy the POS saved (only while signed in: a page that
// lands on the sign-in form drops the copy)
function posPage(request) {
    const live = fetch(request).then((response) => {
        if (response.redirected && new URL(response.url).pathname === '/login') caches.delete(POS_SHELL);
        return response;
    });
    const slow = new Promise((resolve, reject) => setTimeout(() => reject(new Error('timeout')), 6000));
    return Promise.race([live, slow]).catch(() =>
        caches.open(POS_SHELL).then((cache) => cache.match(request, { ignoreSearch: true })).then((hit) => hit || live));
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;
    if (request.mode === 'navigate') {
        if (url.pathname === '/pos') event.respondWith(posPage(request));
        return;
    }
    if (!(url.pathname.startsWith('/build/') || url.pathname.startsWith('/fonts/') || url.pathname.startsWith('/icons/') || (STATIC.test(url.pathname) && !url.pathname.startsWith('/storage/')))) return;

    event.respondWith(
        caches.match(request).then((hit) => {
            const network = fetch(request)
                .then((response) => {
                    if (response.ok) { const copy = response.clone(); caches.open(CACHE).then((cache) => cache.put(request, copy)).catch(() => null); }
                    return response;
                })
                .catch(() => hit);
            return hit || network;
        })
    );
});

// Web Push (App\Services\Push\WebPushClient): shown by the system with its own sound, even with no page open. It stays on
// the screen until someone presses it. Pages that are open are told too, so they ring their loud bell at once.
const here = (url) => { try { const u = new URL(url || '/orders', self.location.origin); return u.origin === self.location.origin ? u.href : self.location.origin + '/orders'; } catch { return self.location.origin + '/orders'; } };

self.addEventListener('push', (event) => {
    let data = {};
    try { data = event.data ? event.data.json() : {}; } catch {}
    event.waitUntil(Promise.all([
        self.registration.showNotification(data.title || 'EgHub', {
            body: data.body || '',
            icon: '/icons/eghub-192.png',
            tag: [data.type || 'eghub', data.order || data.reservation || data.booking || Date.now()].join('-'),
            renotify: true,
            requireInteraction: true,
            data: { url: here(data.url) },
        }),
        self.clients.matchAll({ type: 'window', includeUncontrolled: true })
            .then((pages) => pages.forEach((page) => page.postMessage({ type: 'eg-push' }))),
    ]));
});

// pressing it: the page that already shows the place, else any open page taken there, else a new window
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = here(event.notification.data && event.notification.data.url);
    event.waitUntil(self.clients.matchAll({ type: 'window' }).then(async (pages) => {
        const there = pages.find((page) => new URL(page.url).pathname === new URL(url).pathname);
        if (there) return there.focus();
        // never the till: a sale may be half rung up in it
        const other = pages.find((page) => new URL(page.url).pathname !== '/pos');
        if (other) {
            try { await other.navigate(url); return await other.focus(); } catch {}
        }
        return self.clients.openWindow(url);
    }));
});
