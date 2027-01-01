// The service worker. Without a connection it opens the form of a refuelling, which it keeps on the phone, and for every
// other page it shows offline.html. It also sends what was entered meanwhile, where the browser lets it (Background Sync).
//
// The form is the only page that is kept. It holds the names of the vehicles and their latest readings, so it belongs to
// the one who is signed in: it goes when they sign out, or when somebody else signs in.
importScripts('outbox.js');

// The start of the SHA-256 of offline.html, so that a phone fetches it again when it changes. A test compares them.
const VERSION = '87a79e97c95b';
const CACHE = `bikelog-offline-${VERSION}`;
const OFFLINE = new URL('offline.html', self.location).href;

const FORM = new URL('dashboard/refueling/new', self.location).href;
const FILES = new URL('build/', self.location).href;
// A page that nothing was changed on since is good for this long.
const KEEPS = 30 * 60 * 1000;
// With a weak signal a page can take minutes, and the pump is waiting.
const PATIENCE = 4000;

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
    const { request } = event;
    if (request.method !== 'GET') {
        // A form is kept on the screen by assets/js/common/offline.js, and a refuelling in the outbox.
        return;
    }
    if (request.mode === 'navigate') {
        event.respondWith(answerPage(event));
    } else if (request.url.startsWith(FILES)) {
        event.respondWith(answerFile(request));
    }
});

let formWork = Promise.resolve();

self.addEventListener('message', (event) => {
    const work = { 'keep-form': () => keepForm(event.data), 'forget-form': () => caches.delete(outbox.FORM) }[event.data?.type];
    if (work) {
        // One after another: a form that is being fetched while somebody signs out is forgotten all the same.
        formWork = formWork.then(work).catch(() => {});
        event.waitUntil(formWork);
    }
});

self.addEventListener('sync', (event) => {
    if (event.tag === outbox.SYNC) {
        event.waitUntil(sendOutbox());
    }
});

async function answerPage(event) {
    const answer = fromServer(event);
    const kept = isForm(event.request.url) ? await keptForm() : null;
    try {
        return await (kept ? within(answer, PATIENCE) : answer);
    } catch (error) {
        return kept ?? (await caches.match(OFFLINE)) ?? Response.error();
    }
}

// Without a connection Firefox gives an answer that is an error for the page that was asked for ahead, and Chrome none.
async function fromServer(event) {
    const early = await event.preloadResponse;

    return early && early.type !== 'error' ? early : fetch(event.request);
}

async function answerFile(request) {
    const kept = await inFormCache(request.url);
    if (!kept) {
        return fetch(request);
    }
    // With a hash in its name it never changes.
    if (/\.[0-9a-f]{8}\.[^/]+$/.test(request.url)) {
        return kept;
    }
    try {
        return await within(fetch(request), PATIENCE);
    } catch (error) {
        return kept;
    }
}

// The form, or that of one vehicle: its script chooses the vehicle from the address.
function isForm(address) {
    const [url] = address.split('#');

    return url === FORM || (url.startsWith(`${FORM}/`) && /^[0-9a-f-]{36}$/i.test(url.slice(FORM.length + 1)));
}

function within(answer, time) {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('It takes too long.')), time);
        answer.then(resolve, reject).finally(() => clearTimeout(timer));
    });
}

// Only looks: opening a cache makes an empty one.
function inFormCache(url) {
    return caches.match(url, { cacheName: outbox.FORM });
}

// The form says of itself that it was kept, so that its script knows what may be out of date.
async function keptForm() {
    const kept = await inFormCache(FORM);
    if (!kept) {
        return null;
    }

    return new Response((await kept.text()).replace('<html ', '<html data-kept '), { headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
}

/**
 * Keeps the form as it is now, with the files it needs. The pages ask for it
 * (assets/js/common/outbox.js) and say who is signed in, in which language,
 * and whether something was saved just now.
 */
async function keepForm({ user, language, isChanged }) {
    const cache = await caches.open(outbox.FORM);
    const owner = `${user} ${language}`;
    const kept = await cache.match(FORM);
    if (kept && kept.headers.get('X-Kept-For') !== owner) {
        await caches.delete(outbox.FORM);
    } else if (kept && !isChanged && Date.now() - Number(kept.headers.get('X-Kept-At')) < KEEPS) {
        return;
    }

    // The header leaves the messages for the page they are meant for (templates/base.html.twig).
    const page = await fetch(FORM, { credentials: 'same-origin', redirect: 'manual', cache: 'no-store', headers: { 'X-BikeLog-Keep': '1' } });
    const html = page.ok ? await page.text() : '';
    if (!html.includes(`data-user="${user}"`)) {
        return;
    }

    const files = await caches.open(outbox.FORM);
    const needed = filesIn(html, FORM);
    for (const sheet of needed.filter((url) => /\.css(\?|$)/.test(url))) {
        needed.push(...filesIn(await (await keepFile(files, sheet)).text(), sheet));
    }
    await Promise.all(needed.map((url) => keepFile(files, url)));
    await files.put(FORM, new Response(html, { headers: { 'Content-Type': 'text/html; charset=UTF-8', 'X-Kept-For': owner, 'X-Kept-At': String(Date.now()) } }));
    for (const { url } of await files.keys()) {
        if (url !== FORM && !needed.includes(url)) {
            await files.delete(url);
        }
    }
}

// The files of the app that a page or a style sheet names.
function filesIn(text, base) {
    const named = [...text.matchAll(/(?:src|href)="([^"]+)"|url\(["']?([^"')]+)["']?\)/g)].map(([, page, sheet]) => new URL(page ?? sheet, base).href);

    return [...new Set(named)].filter((url) => url.startsWith(FILES));
}

async function keepFile(files, url) {
    const kept = await files.match(url);
    if (kept && /\.[0-9a-f]{8}\.[^/]+$/.test(url)) {
        return kept;
    }
    const file = await fetch(url);
    if (!file.ok) {
        throw new Error(`There is no ${url}.`);
    }
    await files.put(url, file.clone());

    return file;
}

async function sendOutbox() {
    const result = await outbox.sendAll(new URL('dashboard/pump-stops', self.location).href);
    for (const page of await self.clients.matchAll()) {
        page.postMessage({ type: 'outbox-sent', result });
    }
    if (result.state === 'noConnection') {
        // The browser then tries again by itself.
        throw new Error('There is no connection yet.');
    }
}
