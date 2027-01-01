const test = require('node:test');
const assert = require('node:assert/strict');

const outbox = require('../../../public/outbox');

const { deliver, post } = outbox;

const entries = ['one', 'two', 'three'].map((id) => ({ id, user: 'rider', stop: { id } }));

// Sends them with the given answers, and tells what was done with each.
async function deliverWith(answers) {
    const log = [];
    const result = await deliver(entries, {
        send: async ({ id }) => { log.push(`send ${id}`); return { state: answers[id] }; },
        take: async ({ id }) => { log.push(`remove ${id}`); },
        refuse: async ({ id }) => { log.push(`mark ${id}`); },
    });

    return { log, result };
}

test('what the server took is removed, also what has to be corrected there', async () => {
    const { log, result } = await deliverWith({ one: 'recorded', two: 'waiting', three: 'recorded' });

    assert.deepEqual(log, ['send one', 'remove one', 'send two', 'remove two', 'send three', 'remove three']);
    assert.deepEqual(result, { recorded: 2, waiting: 1, left: 0, state: 'sent' });
});

test('without a connection the rest stays and is not even tried: each is measured from the one before', async () => {
    for (const state of ['noConnection', 'signedOut']) {
        const { log, result } = await deliverWith({ one: 'recorded', two: state });

        assert.deepEqual(log, ['send one', 'remove one', 'send two']);
        assert.deepEqual(result, { recorded: 1, waiting: 0, left: 2, state });
    }
});

test('one that the server cannot read, or of somebody else, stays and holds up no other', async () => {
    const { log, result } = await deliverWith({ one: 'unreadable', two: 'somebodyElse', three: 'recorded' });

    assert.deepEqual(log, ['send one', 'mark one', 'send two', 'send three', 'remove three']);
    assert.deepEqual(result, { recorded: 1, waiting: 0, left: 2, state: 'sent' });
});

test('only an answer of BikeLog counts as one', async (t) => {
    const answer = (response) => {
        t.mock.method(globalThis, 'fetch', async () => response);
        return post('/dashboard/pump-stops', entries[0], true);
    };
    const json = (status, content) => new Response(JSON.stringify(content), { status });

    assert.deepEqual(await answer(json(200, { state: 'recorded' })), { state: 'recorded' });
    assert.deepEqual(await answer(json(422, { state: 'rejected', problems: [] })), { state: 'rejected', problems: [] });
    assert.deepEqual(await answer({ type: 'opaqueredirect', status: 0 }), { state: 'signedOut' });
    assert.deepEqual(await answer(json(503, { state: 'again' })), { state: 'noConnection' });
    assert.deepEqual(await answer(new Response('<html>Wi-Fi password</html>')), { state: 'noConnection' });
    assert.deepEqual(await answer(json(200, null)), { state: 'noConnection' });

    t.mock.method(globalThis, 'fetch', async () => { throw new TypeError('Failed to fetch'); });
    assert.deepEqual(await post('/dashboard/pump-stops', entries[0], true), { state: 'noConnection' });
});

test('a database that never answers does not keep a refuelling waiting', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const opening = {};
    let written = 0;
    globalThis.indexedDB = { open: () => opening };
    try {
        const kept = assert.rejects(outbox.put({ id: 'one' }), /does not answer/);
        t.mock.timers.tick(3000);
        await kept;

        // It answers after all, when the refuelling was sent without it.
        let isClosed = false;
        opening.result = { transaction: () => { written += 1; }, close: () => { isClosed = true; } };
        opening.onsuccess();
        await new Promise((resolve) => { setImmediate(resolve); });
        assert.deepEqual([written, isClosed], [0, true]);
    } finally {
        delete globalThis.indexedDB;
    }
});

test('looking whether something is there does not make the database', async () => {
    let opened = 0;
    globalThis.indexedDB = { databases: async () => [{ name: 'another' }], open: () => { opened += 1; return {}; } };
    try {
        assert.deepEqual(await outbox.list('rider'), []);
        assert.equal(opened, 0);
    } finally {
        delete globalThis.indexedDB;
    }
});

test('one that only has photos so far is not finished, and nothing is wrong with it', () => {
    const turn = { odometer: null, reading: null };

    assert.equal(outbox.isWithoutFigures({ paid: null, turns: [turn] }), true);
    assert.equal(outbox.isWithoutFigures({ paid: 15.5, turns: [turn] }), false);
    assert.equal(outbox.isWithoutFigures({ paid: null, turns: [turn, { ...turn, reading: 4 }] }), false);
});
