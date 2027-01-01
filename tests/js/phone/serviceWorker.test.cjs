const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../../public/sw.js'), 'utf8');

// Runs the worker with a stand-in for the browser around it.
function startWorker({ fetch, existing = [] }) {
    const handlers = {};
    const stores = new Map(existing.map((name) => [name, new Map()]));
    const caches = {
        open: async (name) => {
            if (!stores.has(name)) {
                stores.set(name, new Map());
            }
            return { add: async (request) => { stores.get(name).set(request.url, `kept ${request.url}`); } };
        },
        keys: async () => [...stores.keys()],
        delete: async (name) => stores.delete(name),
        match: async (url) => [...stores.values()].map((store) => store.get(url)).find(Boolean),
    };
    const self = {
        location: { href: 'https://bikelog.test/sw.js' },
        addEventListener: (type, handler) => { handlers[type] = handler; },
        skipWaiting: async () => {},
        clients: { claim: async () => {} },
        registration: { navigationPreload: { enable: async () => {} } },
    };
    self.location.toString = () => self.location.href;
    vm.runInNewContext(source, {
        self, caches, fetch, URL, Response: { error: () => 'network error' }, Request: class { constructor(url) { this.url = url; } },
    });

    return {
        stores,
        run: async (type) => {
            let work;
            handlers[type]({ waitUntil: (promise) => { work = promise; } });
            await work;
        },
        ask: (request, preloadResponse) => {
            let answer = null;
            handlers.fetch({ request, preloadResponse: Promise.resolve(preloadResponse), respondWith: (promise) => { answer = promise; } });
            return answer;
        },
    };
}

const page = { mode: 'navigate', method: 'GET', url: 'https://bikelog.test/dashboard' };
const offline = async () => { throw new TypeError('Failed to fetch'); };

test('without a connection a page is answered with the one that was kept', async () => {
    const worker = startWorker({ fetch: offline });
    await worker.run('install');

    assert.equal(await worker.ask(page), 'kept https://bikelog.test/offline.html');
});

test('with a connection the page comes from the server and is not kept', async () => {
    const worker = startWorker({ fetch: async (request) => `fresh ${request.url}` });
    await worker.run('install');

    assert.equal(await worker.ask(page), 'fresh https://bikelog.test/dashboard');
    assert.equal(await worker.ask(page, 'asked for ahead'), 'asked for ahead');
    assert.deepEqual([...worker.stores.values()].flatMap((store) => [...store.keys()]), ['https://bikelog.test/offline.html']);
});

test('a form that is sent and everything that is not a page are left to the browser', async () => {
    const worker = startWorker({ fetch: offline });

    assert.equal(worker.ask({ ...page, method: 'POST' }), null);
    assert.equal(worker.ask({ ...page, mode: 'cors' }), null);
});

test('a new version clears what the old one kept, and nothing else', async () => {
    const worker = startWorker({ fetch: offline, existing: ['bikelog-offline-old', 'another'] });
    await worker.run('install');
    await worker.run('activate');

    assert.equal(worker.stores.has('bikelog-offline-old'), false);
    assert.equal(worker.stores.has('another'), true);
    assert.equal(worker.stores.size, 2);
});
