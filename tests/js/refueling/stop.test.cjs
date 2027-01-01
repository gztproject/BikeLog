const test = require('node:test');
const assert = require('node:assert/strict');

const { currenciesAfter, figuresAfter, lastAfter, litresOf, newId, splitTurns, timeOf } = require('../../../assets/js/refueling/stop');

const figures = { previous: { odometer: 20000, day: '2027-01-01' }, lastFull: { odometer: 20000, litresSince: 0 }, purchase: 15000, average: 5 };
const turn = (odometer, reading, more = {}) => ({ vehicle: 'mine', odometer, reading, full: true, follows: true, ...more });
const stop = (day, turns, time = null) => ({ day, time, turns });

test('the next refuelling is measured from the one that is still on the phone', () => {
    const after = figuresAfter(figures, 'mine', [stop('2027-01-02', [turn(20200, 10)])]);

    assert.deepEqual(after, { ...figures, previous: { odometer: 20200, day: '2027-01-02' }, lastFull: { odometer: 20200, litresSince: 0 }, waits: null });
});

test('a partial one leaves its litres for the next full tank', () => {
    const after = figuresAfter(figures, 'mine', [stop('2027-01-02', [turn(20100, 4.2, { full: false })]), stop('2027-01-02', [turn(20150, 3.1, { full: false })])]);

    assert.deepEqual(after.lastFull, { odometer: 20000, litresSince: 7.3 });
    assert.equal(after.previous.odometer, 20150);
});

test('they count in the order they happened, whenever they were entered', () => {
    const after = figuresAfter(figures, 'mine', [stop('2027-01-02', [turn(20400, 10)], '16:00'), stop('2027-01-02', [turn(20200, 10)], '09:00')]);

    assert.equal(after.previous.odometer, 20400);
    assert.equal(figuresAfter(figures, 'mine', [stop('2026-12-30', [turn(19900, 10)])]), figures);
});

test('one without a full tank before it measures nothing', () => {
    assert.equal(figuresAfter(figures, 'mine', [stop('2027-01-02', [turn(20100, 4, { full: false, follows: false })])]).lastFull, null);
});

test('after one without figures nothing can be measured, until there is one to measure from', () => {
    const photos = stop('2027-01-02', [turn(null, null)]);

    assert.deepEqual(figuresAfter(figures, 'mine', [photos]), { ...figures, waits: '2027-01-02' });
    const after = figuresAfter(figures, 'mine', [photos, stop('2027-01-03', [turn(20400, 10)])]);
    assert.deepEqual([after.waits, after.lastFull], [null, { odometer: 20400, litresSince: 0 }]);
    assert.equal(figuresAfter(figures, 'mine', [photos, stop('2027-01-03', [turn(20400, 4, { full: false })])]).lastFull, null);
});

test('only the part of the vehicle counts, and only its own stops', () => {
    const both = stop('2027-01-02', [turn(5000, 12.4, { vehicle: 'other' }), turn(20100, 20.1, { full: false })]);

    assert.equal(litresOf(both, 1), 7.7);
    assert.equal(figuresAfter(figures, 'mine', [both]).lastFull.litresSince, 7.7);
    assert.equal(figuresAfter(figures, 'third', [both]), figures);
});

test('an id is a random UUID also where the browser has none to give', () => {
    const ids = new Set(Array.from({ length: 50 }, newId));

    assert.equal(ids.size, 50);
    ids.forEach((id) => assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/));
});

test('the time has two digits each', () => {
    assert.equal(timeOf(new Date(2027, 0, 2, 9, 5)), '09:05');
});

test('the currency that was paid with last comes first, also when that is still on the phone', () => {
    const paid = (day, currency, amount = 10, time = null) => ({ ...stop(day, [turn(20200, 10)], time), paid: amount, currency });
    const offered = ['EUR', 'CHF', 'ALL', 'HUF', 'RSD'];

    assert.deepEqual(currenciesAfter(offered, []), offered);
    assert.deepEqual(currenciesAfter(offered, [paid('2027-01-03', 'RSD'), paid('2027-01-02', 'HUF'), paid('2027-01-03', 'HUF', 10, '23:00')]), ['HUF', 'RSD', 'EUR', 'CHF', 'ALL']);
    assert.deepEqual(currenciesAfter(offered, [paid('2027-01-02', 'HUF', null)]), offered, 'photos alone say nothing of a currency');
});

test('the form begins with those who were there the last time, also when that is still on the phone', () => {
    const known = [{ vehicle: 'mine', name: '' }, { vehicle: 'other', name: '' }];
    const before = turn(null, 2, { vehicle: null, name: '' });
    const maja = turn(null, 9, { vehicle: null, name: 'Maja' });
    const mine = turn(20200, 20, { name: '' });

    assert.equal(lastAfter(known, []), known);
    assert.deepEqual(lastAfter(known, [stop('2027-01-03', [before, maja, mine]), stop('2027-01-02', [mine])]), [{ vehicle: null, name: 'Maja' }, { vehicle: 'mine', name: '' }]);
    assert.deepEqual(lastAfter(known, [stop('2027-01-03', [mine])]), [{ vehicle: 'mine', name: '' }]);
    assert.equal(lastAfter(known, [stop('2027-01-03', [turn(null, null, { name: '' })])]), known, 'photos alone do not say who else was there');
});

test('somebody who was there before is told from those the form is about', () => {
    const before = turn(null, 2, { vehicle: null, name: '' });
    const mine = turn(20200, 20, { name: '' });

    assert.deepEqual(splitTurns([before, mine]), { before, there: [mine] });
    assert.deepEqual(splitTurns([mine, before]), { before: null, there: [mine, before] });
    assert.deepEqual(splitTurns([{ ...before, name: 'Maja' }, mine]).before, null);
    assert.deepEqual(splitTurns([{ ...before, odometer: 7000 }, mine]).before, null);
});
