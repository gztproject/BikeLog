const test = require('node:test');
const assert = require('node:assert/strict');

const examples = require('../../Fixtures/consumption.json');
const { lowestOdometer, parseDay, reckon, startOfTrip } = require('../../../assets/js/refueling/figures');

const vehicle = {
    purchase: 10000,
    previous: { odometer: 38412, day: '2026-12-22' },
    lastFull: { odometer: 38412, litresSince: 0 },
    onlyOn: null,
    average: 4.85,
    leastFuel: 3,
};
const tank = { day: '2026-12-31', odometer: 38671, litres: 12.4, paid: 18.23, full: true, previousIsRecorded: true };
const round = ({ consumption, pricePerLitre, verdict }) => [
    consumption && Number(consumption.toFixed(2)),
    pricePerLitre && Number(pricePerLitre.toFixed(3)),
    verdict,
];

test('reads a day the way it is written, and nothing that is not a day', () => {
    assert.equal(parseDay('31. 12. 2026'), '2026-12-31');
    assert.equal(parseDay('05.01.2026'), '2026-01-05');
    for (const text of ['', null, '31. 2. 2026', '1. 13. 2026', '2026-12-31', '31. 12.']) {
        assert.equal(parseDay(text), null, String(text));
    }
});

test('works out the consumption and the price per litre, and compares with the average', () => {
    assert.deepEqual(round(reckon(vehicle, tank)), [4.79, 1.47, 'below']);
    assert.deepEqual(round(reckon(vehicle, { ...tank, litres: 13 })), [5.02, 1.402, 'above']);
    assert.deepEqual(round(reckon({ ...vehicle, average: 4.79 }, tank)), [4.79, 1.47, 'equal']);
    assert.deepEqual(round(reckon({ ...vehicle, average: null }, tank)), [4.79, 1.47, null]);
});

test('shows only what the figures typed so far can tell', () => {
    assert.deepEqual(round(reckon(vehicle, { ...tank, odometer: null })), [null, 1.47, null]);
    assert.deepEqual(round(reckon(vehicle, { ...tank, litres: null })), [null, null, null]);
    assert.deepEqual(round(reckon(vehicle, { ...tank, litres: 0 })), [null, null, null]);
    assert.deepEqual(round(reckon(vehicle, { ...tank, paid: null })), [4.79, null, 'below']);
    assert.deepEqual(round(reckon(vehicle, { ...tank, odometer: 38412 })), [null, 1.47, null]);
    assert.deepEqual(round(reckon(vehicle, { ...tank, paid: 0 })), [4.79, 0, 'below']);
});

// tests/Controller/Refueling/RefuelingPreviewTest.php saves the same ones.
for (const { name, corrected, typed, previous, lastFull, consumption, verdict } of examples) {
    test(`shows what is saved: ${name}`, () => {
        const figures = {
            previous: previous === null ? null : { odometer: previous, day: '2026-12-22' },
            lastFull,
            onlyOn: corrected === null ? null : '2026-12-31',
            average: 5,
            leastFuel: 3,
        };
        const shown = reckon(figures, { ...typed, day: '2026-12-31', paid: 20 });
        assert.deepEqual([shown.consumption && Number(shown.consumption.toFixed(4)), shown.verdict], [consumption, verdict]);
    });
}

test('says why there is no consumption', () => {
    assert.deepEqual(round(reckon({ ...vehicle, previous: null, lastFull: null }, tank)), [null, 1.47, 'first']);
    assert.deepEqual(round(reckon(vehicle, { ...tank, previousIsRecorded: false })), [null, 1.47, 'missing']);
    assert.deepEqual(round(reckon(vehicle, { ...tank, day: '2026-12-21' })), [null, 1.47, 'later']);
    // A part of a tank measures nothing on any day.
    assert.deepEqual(round(reckon(vehicle, { ...tank, day: '2026-12-21', full: false })), [null, 1.47, 'notFull']);
    // The same day still follows on.
    assert.equal(reckon(vehicle, { ...tank, day: '2026-12-22' }).verdict, 'below');
});

test('a correction is measured from the one before it only while it stays on its day', () => {
    const correction = { ...vehicle, purchase: undefined, onlyOn: '2026-12-31' };
    assert.deepEqual(round(reckon(correction, tank)), [4.79, 1.47, 'below']);
    assert.equal(reckon(correction, { ...tank, day: '2026-12-30' }).verdict, 'later');
    // Which readings are possible depends on the entries around it: the server says.
    assert.equal(lowestOdometer(correction, '2026-12-31'), null);
});

test('knows where the trip began', () => {
    assert.equal(startOfTrip(vehicle, '2026-12-31', true), 38412);
    assert.equal(startOfTrip({ ...vehicle, previous: null }, '2026-12-31', true), 10000);
    assert.equal(startOfTrip(vehicle, '2026-12-31', false), null);
    assert.equal(startOfTrip(vehicle, '2026-12-01', true), null);
});

test('knows the lowest reading that can be right', () => {
    assert.equal(lowestOdometer(vehicle, '2026-12-31'), 38412);
    assert.equal(lowestOdometer(vehicle, '2026-12-01'), 10000);
    assert.equal(lowestOdometer({ ...vehicle, previous: null }, '2026-12-31'), 10000);
});
