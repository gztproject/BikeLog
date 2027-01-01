const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../../public/sw.js'), 'utf8');
const HOME = 'https://bikelog.test';
const FORM = `${HOME}/dashboard/refueling/new`;

// Runs the worker with a stand-in for the browser around it. Time does not pass unless a test waits for it.
function startWorker({ fetch, existing = [], sendAll = async () => ({ state: 'sent' }), patience = (work) => setTimeout(work, 20) }) {
    const handlers = {};
    const stores = new Map(existing.map((name) => [name, new Map()]));
    const urlOf = (request) => request.url ?? request;
    const messages = [];
    const caches = {
        open: async (name) => {
            if (!stores.has(name)) {
                stores.set(name, new Map());
            }
            const store = stores.get(name);

            return {
                add: async (request) => { store.set(urlOf(request), new Response(`kept ${urlOf(request)}`)); },
                put: async (request, response) => { store.set(urlOf(request), response); },
                match: async (request) => store.get(urlOf(request))?.clone(),
                delete: async (request) => store.delete(urlOf(request)),
                keys: async () => [...store.keys()].map((url) => ({ url })),
            };
        },
        keys: async () => [...stores.keys()],
        delete: async (name) => stores.delete(name),
        match: async (url, { cacheName } = {}) => [...stores].filter(([name]) => !cacheName || name === cacheName).map(([, store]) => store.get(url)).find(Boolean)?.clone(),
    };
    const self = {
        location: { href: `${HOME}/sw.js`, toString: () => `${HOME}/sw.js` },
        addEventListener: (type, handler) => { handlers[type] = handler; },
        skipWaiting: async () => {},
        clients: { claim: async () => {}, matchAll: async () => [{ postMessage: (message) => messages.push(message) }] },
        registration: { navigationPreload: { enable: async () => {} } },
    };
    vm.runInNewContext(source, {
        self, caches, fetch, URL, Response, clearTimeout, setTimeout: patience, Date, Error,
        Request: class { constructor(url) { this.url = url; } },
        importScripts: () => {},
        outbox: { FORM: 'bikelog-form', SYNC: 'bikelog-outbox', sendAll },
    });

    return {
        stores,
        messages,
        run: async (type, event = {}) => {
            let work;
            handlers[type]({ ...event, waitUntil: (promise) => { work = promise; } });
            await work;
        },
        ask: (request, preloadResponse) => {
            let answer = null;
            handlers.fetch({ request, preloadResponse: Promise.resolve(preloadResponse), respondWith: (promise) => { answer = promise; } });
            return answer?.then((response) => response.text());
        },
        keep: function (data) { return this.run('message', { data: { type: 'keep-form', user: 'rider', language: 'sl', isChanged: false, ...data } }); },
    };
}

const page = { mode: 'navigate', method: 'GET', url: `${HOME}/dashboard` };
const form = { ...page, url: FORM };
const offline = async () => { throw new TypeError('Failed to fetch'); };

// A server that can be switched off or become slow.
function server(files = {}) {
    const asked = [];
    const site = {
        asked,
        state: 'on',
        files: {
            [FORM]: '<html lang="sl" data-user="rider"><link href="/build/app.0a1b2c3d.css"><script src="/build/runtime.js"></script><a href="/dashboard">',
            [`${HOME}/build/app.0a1b2c3d.css`]: 'a { src: url(/build/fonts/barlow.11112222.woff2) } b { background: url("data:image/svg+xml,x") }',
            [`${HOME}/build/runtime.js`]: 'first',
            [`${HOME}/build/fonts/barlow.11112222.woff2`]: 'font',
            ...files,
        },
        fetch: async (request) => {
            const url = request.url ?? request;
            asked.push(url);
            if (site.state === 'off') {
                throw new TypeError('Failed to fetch');
            }
            if (site.state === 'slow') {
                return new Promise(() => {});
            }
            return url in site.files ? new Response(site.files[url]) : new Response('fresh', { status: 200 });
        },
    };

    return site;
}

test('without a connection a page is answered with the one that says so', async () => {
    const worker = startWorker({ fetch: offline });
    await worker.run('install');

    assert.equal(await worker.ask(page), `kept ${HOME}/offline.html`);
    assert.equal(await worker.ask(form), `kept ${HOME}/offline.html`, 'The form is not kept yet.');
});

test('an error for the page that was asked for ahead is no answer, as in Firefox', async () => {
    const worker = startWorker({ fetch: offline });
    await worker.run('install');

    assert.equal(await worker.ask(page, Response.error()), `kept ${HOME}/offline.html`);
});

test('with a connection the page comes from the server and is not kept', async () => {
    const worker = startWorker({ fetch: server().fetch });
    await worker.run('install');

    assert.equal(await worker.ask(page), 'fresh');
    assert.equal(await worker.ask(page, new Response('asked for ahead')), 'asked for ahead');
    assert.deepEqual([...worker.stores.values()].flatMap((store) => [...store.keys()]), [`${HOME}/offline.html`]);
});

test('a form that is sent and everything that is not of the app are left to the browser', async () => {
    const worker = startWorker({ fetch: offline });

    assert.equal(worker.ask({ ...page, method: 'POST' }), undefined);
    assert.equal(worker.ask({ ...page, mode: 'cors' }), undefined);
});

test('the form of a refuelling opens without a connection, with all it needs', async () => {
    const site = server();
    const worker = startWorker({ fetch: site.fetch });
    await worker.keep();
    site.state = 'off';

    for (const url of [FORM, `${FORM}#kept`, `${FORM}/1f205f05-1b17-6912-9256-57e601160b94`]) {
        assert.match(await worker.ask({ ...page, url }), /^<html data-kept lang="sl" data-user="rider">/);
    }
    for (const file of ['app.0a1b2c3d.css', 'runtime.js', 'fonts/barlow.11112222.woff2']) {
        const url = `${HOME}/build/${file}`;
        assert.equal(await worker.ask({ mode: 'no-cors', method: 'GET', url }), site.files[url]);
    }
});

test('with a weak signal the form does not keep the pump waiting', async () => {
    const site = server();
    const worker = startWorker({ fetch: site.fetch });
    await worker.keep();
    site.state = 'slow';

    assert.match(await worker.ask(form), /^<html data-kept /);
});

test('with a connection the form is the one of the server', async () => {
    const site = server();
    const worker = startWorker({ fetch: site.fetch });
    await worker.keep();

    assert.match(await worker.ask(form), /^<html lang="sl"/);
});

test('the form is fetched again after something was saved, and otherwise now and then', async () => {
    const site = server();
    const worker = startWorker({ fetch: site.fetch });
    const times = () => site.asked.filter((url) => url === FORM).length;

    await worker.keep();
    await worker.keep();
    assert.equal(times(), 1);
    await worker.keep({ isChanged: true });
    assert.equal(times(), 2);
    assert.equal(site.asked.filter((url) => url.endsWith('.css')).length, 1, 'A file with a hash in its name is there already.');
});

test('a new release replaces the files of the old one', async () => {
    const site = server();
    const worker = startWorker({ fetch: site.fetch });
    await worker.keep();
    site.files[FORM] = '<html lang="sl" data-user="rider"><script src="/build/app.99998888.js"></script>';
    site.files[`${HOME}/build/app.99998888.js`] = 'new';
    await worker.keep({ isChanged: true });

    assert.deepEqual([...worker.stores.get('bikelog-form').keys()].sort(), [`${HOME}/build/app.99998888.js`, FORM].sort());
});

test('the form of one person is gone when somebody else is signed in', async () => {
    const site = server();
    const worker = startWorker({ fetch: site.fetch });
    await worker.keep();

    // Somebody without a vehicle: the server sends them elsewhere, and there is no form to keep.
    site.files[FORM] = 'another page';
    await worker.keep({ user: 'other' });
    site.state = 'off';
    await worker.run('install').catch(() => {});
    assert.doesNotMatch(await worker.ask(form), /data-user/);
});

test('signing out forgets the form, also one that is on its way', async () => {
    const worker = startWorker({ fetch: server().fetch });
    const keeping = worker.keep();
    await worker.run('message', { data: { type: 'forget-form' } });
    await keeping;
    await worker.ask({ mode: 'no-cors', method: 'GET', url: `${HOME}/build/runtime.js` });

    assert.equal(worker.stores.has('bikelog-form'), false);
});

test('what was entered is sent while no page is open, and the browser tries again without a connection', async () => {
    const sent = { state: 'sent', recorded: 1 };
    const worker = startWorker({ fetch: offline, sendAll: async (url) => { assert.equal(url, `${HOME}/dashboard/pump-stops`); return sent; } });
    await worker.run('sync', { tag: 'bikelog-outbox' });
    assert.deepEqual(worker.messages.map(({ type, result }) => [type, result]), [['outbox-sent', sent]]);

    const without = startWorker({ fetch: offline, sendAll: async () => ({ state: 'noConnection' }) });
    await assert.rejects(without.run('sync', { tag: 'bikelog-outbox' }));
});

test('a new version clears what the old one kept, and nothing else', async () => {
    const worker = startWorker({ fetch: offline, existing: ['bikelog-offline-old', 'bikelog-form', 'another'] });
    await worker.run('install');
    await worker.run('activate');

    assert.equal(worker.stores.has('bikelog-offline-old'), false);
    assert.equal(worker.stores.has('another'), true);
    assert.equal(worker.stores.has('bikelog-form'), true);
    assert.equal(worker.stores.size, 3);
});
