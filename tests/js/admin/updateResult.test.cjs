const test = require('node:test');
const assert = require('node:assert/strict');

const {
    describeBrokenStream,
    describeFailure,
    describeStartError,
    describeSuccess,
    failureLevel,
    fill,
} = require('../../../assets/js/admin/updateResult');

const TEXTS = {
    startFailed: 'The update could not be started.',
    startFailedStatus: 'The server answered with HTTP __STATUS__.',
    startFailedHint: 'Finish the update in a shell.',
    startFailedForbidden: 'Sign in again.',
    alreadyRunning: 'Another update is already running.',
    connectionLost: 'The connection was lost.',
    updated: 'Updated to __VERSION__.',
    unchanged: 'Nothing was changed. Still __VERSION__.',
    rolledBack: 'Failed at "__STEP__" and rolled back to __VERSION__.',
    rollbackFailed: 'Failed at "__STEP__" and the rollback is incomplete.',
    migrations: 'Migrations were not reverted.',
    backup: 'A backup is in var/update-backups.',
    noBackup: 'No backup was made.',
};

const stepLabel = (step) => ({ migrate: 'Run database migrations', preflight: 'Check the server' }[step] || '');

test('fill replaces every occurrence of a placeholder', () => {
    assert.equal(fill('__A__ and __A__, then __B__', { __A__: 'x', __B__: 'y' }), 'x and x, then y');
    assert.equal(fill(undefined, { __A__: 'x' }), '');
});

test('a successful run names the installed version and the backup', () => {
    assert.deepEqual(
        describeSuccess({ version: '1.2.0', flags: ['backup'] }, TEXTS, '1.2.0-rc.1'),
        ['Updated to 1.2.0.', 'A backup is in var/update-backups.']
    );
    assert.deepEqual(describeSuccess({ flags: [] }, TEXTS, '1.2.0'), ['Updated to 1.2.0.']);
});

test('a stop before the checkout says nothing changed and why', () => {
    const event = { outcome: 'unchanged', step: 'preflight', flags: [], detail: 'PHP extension "gd" is not loaded.' };

    assert.deepEqual(
        describeFailure(event, TEXTS, '1.1.0', stepLabel),
        ['Nothing was changed. Still 1.1.0.', 'PHP extension "gd" is not loaded.']
    );
    assert.equal(failureLevel(event), 'warning');
});

test('a run refused by the lock of the script reads like the 409 of the page', () => {
    const event = { outcome: 'unchanged', step: 'requirements', flags: ['locked'], detail: 'Another update is already running on this server.' };

    assert.deepEqual(describeFailure(event, TEXTS, '1.1.0', stepLabel), ['Another update is already running.']);
    assert.equal(describeStartError(409, TEXTS), 'Another update is already running.');
});

test('a rollback names the step in the words of the page, and what was left as it is', () => {
    const event = { outcome: 'rolled_back', step: 'migrate', flags: ['migrations', 'backup'], detail: 'Not reverted: Version1.' };

    assert.deepEqual(describeFailure(event, TEXTS, '1.1.0', stepLabel), [
        'Failed at "Run database migrations" and rolled back to 1.1.0.',
        'Migrations were not reverted.',
        'A backup is in var/update-backups.',
        'Not reverted: Version1.',
    ]);
    assert.equal(failureLevel(event), 'warning');
});

test('a rollback after migrations without a backup says there is none', () => {
    const lines = describeFailure({ outcome: 'rolled_back', step: 'cache', flags: ['migrations'] }, TEXTS, '1.1.0', stepLabel);

    assert.deepEqual(lines, ['Failed at "cache" and rolled back to 1.1.0.', 'Migrations were not reverted.', 'No backup was made.']);
});

test('a rollback before migrations does not mention the database', () => {
    const lines = describeFailure({ outcome: 'rolled_back', step: 'frontend', flags: ['backup'] }, TEXTS, '1.1.0', stepLabel);

    assert.deepEqual(lines, ['Failed at "frontend" and rolled back to 1.1.0.']);
});

test('an incomplete rollback is the only failure shown as an error', () => {
    const event = { outcome: 'rollback_failed', step: 'migrate', flags: [], detail: 'cache:clear failed for 1.1.0.' };

    assert.deepEqual(describeFailure(event, TEXTS, '1.1.0', stepLabel), [
        'Failed at "Run database migrations" and the rollback is incomplete.',
        'cache:clear failed for 1.1.0.',
    ]);
    assert.equal(failureLevel(event), 'danger');
});

test('a failure the script said nothing about has no description', () => {
    assert.deepEqual(describeFailure({ outcome: null, step: null, flags: [] }, TEXTS, '1.1.0', stepLabel), []);
    assert.deepEqual(describeFailure({ outcome: 'updated', flags: [] }, TEXTS, '1.1.0', stepLabel), []);
    assert.deepEqual(describeFailure({}, TEXTS, '1.1.0', stepLabel), []);
});

test('an error answer to the start request carries its status and what to do', () => {
    assert.equal(describeStartError(500, TEXTS), 'The server answered with HTTP 500.\nFinish the update in a shell.');
    assert.equal(describeStartError(403, TEXTS), 'The server answered with HTTP 403.\nSign in again.');
    assert.equal(describeStartError(400, TEXTS), 'The server answered with HTTP 400.');
    assert.equal(describeStartError(502, { startFailed: 'Could not start.' }), 'Could not start.');
});

test('a stream that breaks after the script started is a lost connection, whatever the error', () => {
    assert.equal(describeBrokenStream(new TypeError('network error'), true, TEXTS), 'The connection was lost.');
    assert.equal(describeBrokenStream(new Error('Another update is already running.'), false, TEXTS), 'Another update is already running.');
    assert.equal(describeBrokenStream(new Error(''), false, TEXTS), 'The update could not be started.');
});
