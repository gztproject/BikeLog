const test = require('node:test');
const assert = require('node:assert/strict');

const { mixed, readShare, sharesToPassOn, stopOf, vehicleWith } = require('../../../assets/js/refueling/share');

const ANA = '1f205f41-5323-61d0-9c54-15ffb8ea8997';
const EVA = '1f205f41-5344-6a10-8f0e-15ffb8ea8997';
const ADDRESS = 'https://bikelog.example/dashboard/refueling/new';
const CURRENCIES = ['EUR', 'HUF'];
const turn = (vehicle, reading, more = {}) => ({ vehicle, name: '', odometer: null, reading, full: true, follows: true, ...more });
const stop = {
    id: '7c9e6679-7425-40de-944b-e07fc1f90ae7', day: '2027-01-02', time: '14:05', latitude: 46.056946, longitude: -14.505751,
    paid: 38.72, currency: 'EUR', euros: null, comment: 'Not for others.',
    turns: [turn('mine', 11.42), turn('mine too', 20.05), turn(null, 25, { name: 'Maja & co', odometer: 54321, full: false })],
};
const hashOf = (link) => link.slice(ADDRESS.length);

test('everybody else gets a link with their part, and nothing of the others', () => {
    const shared = sharesToPassOn(stop, ADDRESS);

    assert.equal(shared.length, 1);
    assert.deepEqual([shared[0].name, shared[0].isBefore, shared[0].litres, shared[0].paid], ['Maja & co', false, 4.95, 7.67]);
    assert.doesNotMatch(shared[0].link, /Maja|comment|mine|38\.72/);
    assert.ok(shared[0].link.length < 250, 'A short link makes a code that is easy to read.');
});

test('the form of the other one reads what was written', () => {
    const share = readShare(hashOf(sharesToPassOn(stop, ADDRESS)[0].link), CURRENCIES);

    assert.deepEqual({ ...share, id: null }, {
        id: null, day: '2027-01-02', time: '14:05', latitude: 46.05695, longitude: -14.50575, litres: 4.95, paid: 7.67, currency: 'EUR', euros: null, odometer: 54321, full: false,
    });
    assert.deepEqual(stopOf(share, EVA, 'hers'), {
        id: mixed(share.id, EVA), day: '2027-01-02', time: '14:05', latitude: 46.05695, longitude: -14.50575, paid: 7.67, currency: 'EUR', euros: null, comment: '',
        turns: [{ vehicle: 'hers', name: '', odometer: 54321, reading: 4.95, full: false, follows: true }],
    });
});

test('another currency takes its euros along once they are known', () => {
    const inForints = { ...stop, paid: 12000, currency: 'HUF' };

    assert.equal(readShare(hashOf(sharesToPassOn(inForints, ADDRESS)[0].link), CURRENCIES).euros, null);
    const share = readShare(hashOf(sharesToPassOn({ ...inForints, euros: 31.06 }, ADDRESS)[0].link), CURRENCIES);
    assert.deepEqual([share.paid, share.currency, share.euros], [2376, 'HUF', 6.15]);
});

test('without a place, a time or a price it says so', () => {
    const share = readShare(hashOf(sharesToPassOn({ ...stop, latitude: null, longitude: null, time: null, paid: null }, ADDRESS)[0].link), CURRENCIES);

    assert.deepEqual([share.latitude, share.longitude, share.time, share.paid, share.litres], [null, null, null, null, 4.95]);
});

test('the one who was there before has a part as well, and one without a reading has none', () => {
    const shared = sharesToPassOn({ ...stop, turns: [turn(null, 8), turn('mine', 20), turn(null, null)] }, ADDRESS);

    assert.deepEqual(shared.map(({ isBefore, litres }) => [isBefore, litres]), [[true, 8]]);
});

test('a code that is read twice is one refuelling, and one that two people read is two', () => {
    const [first, second] = sharesToPassOn({ ...stop, turns: [turn('mine', 10), turn(null, 15), turn(null, 20)] }, ADDRESS).map(({ link }) => readShare(hashOf(link), CURRENCIES));
    const ids = [stopOf(first, ANA, 'x').id, stopOf(first, EVA, 'x').id, stopOf(second, ANA, 'x').id, stop.id];

    assert.equal(stopOf(first, ANA, 'x').id, ids[0]);
    assert.equal(new Set(ids).size, 4);
    ids.forEach((id) => assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/));
});

test('anything else is not taken', () => {
    const good = hashOf(sharesToPassOn(stop, ADDRESS)[0].link);

    assert.ok(readShare(good, CURRENCIES));
    for (const bad of [
        '', '#share=', '#share=2' + good.slice(8), good.replace('2027-01-02', '2027-02-31'), good.replace(/&l=[^&]+/, ''), good.replace(/&l=[^&]+/, '&l=-3'),
        good.replace(/&l=[^&]+/, '&l=0'), good.replace('in=EUR', 'in=XXX'), good.replace(/&id=[^&]+/, '&id=1'), good.replace('#share', '#kept'),
    ]) {
        assert.equal(readShare(bad, CURRENCIES), null, bad);
    }
    const odd = readShare(good.replace(/&paid=[^&]+/, '&paid=<b>').replace(/&km=[^&]+/, '&km=1e9').replace(/&time=[^&]+/, '&time=25:00').replace(/&at=[^&]+/, '&at=here'), CURRENCIES);
    assert.deepEqual([odd.paid, odd.odometer, odd.time, odd.latitude], [null, null, null, null]);
});

test('an odometer tells which vehicle it was', () => {
    const vehicles = [
        { id: 'a', figures: { previous: { odometer: 20000 }, purchase: 10000 } },
        { id: 'b', figures: { previous: null, purchase: 53000 } },
        { id: 'c', figures: { previous: { odometer: 90000 }, purchase: 0 } },
    ];

    assert.equal(vehicleWith(54321, vehicles), 'b');
    assert.equal(vehicleWith(20150, vehicles), 'a');
    assert.equal(vehicleWith(500, vehicles), null);
    assert.equal(vehicleWith(null, vehicles), null);
});
