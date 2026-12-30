/*
 * Micro Projects service worker (F1, docs/planning/ux-borrowed-features-2026-11.md).
 *
 * What it keeps on the device: only the app's shell files (built CSS/JS, fonts, logos, icons) and one
 * offline page. It never stores a page, a Livewire answer or any other response that can hold
 * people's data: those always go to the network. With no network, a page request gets the offline
 * page; nothing is saved or queued offline (online operation with draft recovery, AGENTS.md).
 *
 * X10 T7: the one exception is the offline visits page (/ar|en/offline/visits). It holds no people's data
 * (the data is in the phone's own storage), so it is answered network first and kept in mp-offline-pages-v1
 * to open with no connection, together with the built files it names. Never cached: the session, pack and forms answers of the offline area, or any POST.
 */
const VERSION = 'mp-shell-v6';
// The offline visits page and its files are stored by resources/js/offline/visits.js under this name; kept across versions.
const PAGE_CACHE = 'mp-offline-pages-v1';
const NETWORK_TIMEOUT_MS = 4000;
const SCOPE = new URL(self.registration.scope);
const OFFLINE_PAGE_PATHS = ['ar/offline/visits', 'en/offline/visits'].map((path) => new URL(path, SCOPE).pathname);
const OFFLINE_URL = new URL('offline.html', SCOPE).href;
const PRECACHE = [OFFLINE_URL];
const SHELL_PATHS = ['build/', 'assets/fonts/', 'assets/brand/'].map((path) => new URL(path, SCOPE).pathname);

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(VERSION).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

// The built files a stored page needs, kept beside it: a phone that has visits to send must open the page with no connection after an
// update too, when the shell cache of the previous version is gone. A file already on the device is copied, not fetched again;
// while a new worker takes over (network = false) nothing is fetched, so a slow connection cannot hold the site back.
async function keepFilesOf(page, network) {
    const kept = await caches.open(PAGE_CACHE);
    const files = new Set((await page.text()).match(/\/build\/assets\/[\w.-]+\.(?:js|css)/g));
    await Promise.all([...files].map(async (path) => {
        const file = new URL(path, SCOPE).href;
        if (await kept.match(file)) return;
        const copy = (await caches.match(file)) || (network ? await fetch(file) : null);
        if (!copy?.ok) throw new Error(file);
        await kept.put(file, copy);
    }));
}

async function keepStoredPages() {
    const pages = await caches.open(PAGE_CACHE);
    for (const path of OFFLINE_PAGE_PATHS) {
        const page = await pages.match(new URL(path, SCOPE).href);
        if (page) await keepFilesOf(page, false).catch(() => undefined);
    }
}

// The new page replaces the stored one only when its files are here; a page that was never stored is kept in any case.
async function storePage(key, response) {
    const pages = await caches.open(PAGE_CACHE);
    const ready = await keepFilesOf(response.clone(), true).then(() => true, () => false);
    if (ready || !(await pages.match(key))) await pages.put(key, response);
}

self.addEventListener('activate', (event) => {
    event.waitUntil(
        keepStoredPages().then(() => caches.keys())
            .then((keys) => Promise.all(keys.filter((key) => key.startsWith('mp-shell-') && key !== VERSION && key !== PAGE_CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

// A new build (app-<hash>.css) replaces the previous one, so old builds do not pile up on the device.
async function dropOlderBuilds(cache, url) {
    const match = url.pathname.match(/^(.*\/build\/assets\/[^/]+?)-[A-Za-z0-9_-]{6,}(\.[a-z0-9]+)$/);
    if (!match) return;
    const [, stem, extension] = match;
    for (const key of await cache.keys()) {
        const path = new URL(key.url).pathname;
        if (path !== url.pathname && path.startsWith(stem + '-') && path.endsWith(extension)) await cache.delete(key);
    }
}

function isOfflineVisitsPage(url) {
    return url.origin === SCOPE.origin && OFFLINE_PAGE_PATHS.includes(url.pathname.replace(/\/+$/, ''));
}

// Network first (4 s); only a plain 200 from this site, not redirected, is stored. Failure or timeout: the stored copy.
async function offlineVisitsPage(event, url) {
    const key = new Request(url.origin + url.pathname);
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), NETWORK_TIMEOUT_MS);
    try {
        const response = await fetch(event.request, { signal: controller.signal });
        clearTimeout(timer);
        if (response.status === 200 && response.type === 'basic' && !response.redirected) {
            event.waitUntil(storePage(key, response.clone()).catch(() => undefined));
        }
        return response;
    } catch (_) {
        clearTimeout(timer);
        const stored = await (await caches.open(PAGE_CACHE)).match(key, { ignoreSearch: true });
        return stored || caches.match(OFFLINE_URL);
    }
}

function isShellFile(url) {
    return url.origin === SCOPE.origin && SHELL_PATHS.some((path) => url.pathname.startsWith(path));
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);

    // Pages: always the network; the offline page only when the network is unreachable.
    if (request.mode === 'navigate') {
        if (isOfflineVisitsPage(url)) {
            event.respondWith(offlineVisitsPage(event, url));
            return;
        }
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE_URL)));
        return;
    }

    // Shell files: built files carry a content hash, so the first copy stays right; others refresh in the background.
    if (isShellFile(url)) {
        event.respondWith(caches.open(VERSION).then(async (cache) => {
            const cached = await cache.match(request);
            const network = fetch(request).then((response) => {
                if (response.ok && response.type === 'basic') {
                    cache.put(request, response.clone());
                    event.waitUntil(dropOlderBuilds(cache, url));
                }
                return response;
            }).catch(async (error) => {
                // No network: the copy kept for the offline visits page, if any.
                const stored = await (await caches.open(PAGE_CACHE)).match(request, { ignoreSearch: true });
                if (stored) return stored;
                throw error;
            });
            if (cached) {
                event.waitUntil(network.catch(() => undefined));
                return cached;
            }
            return network;
        }));
    }
    // Everything else (Livewire, search, exports, files): untouched, straight to the network.
});
