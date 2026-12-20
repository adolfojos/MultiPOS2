const CACHE_VERSION = 'multipos2-shell-v21';
const DATA_CACHE = 'multipos2-api-read-v21';

const APP_SHELL_ASSETS = [
    './app/index.html',
    './offline.html',
    './manifest.webmanifest',
    './assets/vendor/sweetalert2/sweetalert2.min.css',
    './assets/vendor/sweetalert2/sweetalert2.all.min.js',
    './assets/css/app.css',
    './assets/js/api-client.js',
    './assets/js/store.js',
    './assets/js/app.js',
    './assets/js/sw-register.js',
    './assets/js/ui/alerts.js',
    './assets/js/ui/modal.js',
    './assets/js/ui/product-card.js',
    './assets/js/ui/customer-picker-modal.js',
    './assets/js/ui/import-excel-modal.js',
    './assets/js/modules/dashboard.js',
    './assets/js/modules/pos.js',
    './assets/js/modules/history.js',
    './assets/js/modules/catalog.js',
    './assets/js/modules/inventory.js',
    './assets/js/modules/contacts.js',
    './assets/js/modules/finances.js',
    './assets/js/modules/reports.js',
    './assets/js/modules/settings.js',
    './assets/js/modules/users.js',
    './assets/js/modules/alerts.js',
    './assets/js/modules/superadmin/overview.js',
    './assets/js/modules/superadmin/tenants.js',
    './assets/js/modules/superadmin/licenses.js',
    './assets/js/modules/superadmin/master-catalog.js',
    './assets/js/modules/superadmin/exchange-rate.js',
    './assets/js/modules/superadmin/audit.js',
    './assets/icons/icon-192.svg',
    './assets/icons/icon-512.svg',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_VERSION).then((cache) => cache.addAll(APP_SHELL_ASSETS))
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(
                keys
                    .filter((key) => key !== CACHE_VERSION && key !== DATA_CACHE)
                    .map((key) => caches.delete(key))
            )
        )
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    if (request.method !== 'GET') {
        return;
    }

    if (url.pathname.includes('/api/v1/sales/pos-catalog') || url.pathname.includes('/api/v1/exchange-rate/current')) {
        event.respondWith(
            fetch(request)
                .then((networkResponse) => {
                    if (networkResponse.ok) {
                        const copy = networkResponse.clone();
                        caches.open(DATA_CACHE).then((cache) => cache.put(request, copy));
                    }
                    return networkResponse;
                })
                .catch(() => caches.match(request))
        );
        return;
    }

    if (url.pathname.includes('/api/v1/')) {
        return;
    }

    event.respondWith(
        fetch(request)
            .then((networkResponse) => {
                if (networkResponse.ok && url.origin === self.location.origin) {
                    const copy = networkResponse.clone();
                    caches.open(CACHE_VERSION).then((cache) => cache.put(request, copy));
                }
                return networkResponse;
            })
            .catch(() =>
                caches.match(request).then((cached) => {
                    if (cached) {
                        return cached;
                    }
                    if (request.mode === 'navigate') {
                        return caches.match('./offline.html');
                    }
                    return new Response('', { status: 503, statusText: 'Offline' });
                })
            )
    );
});
