// What somebody else got at a joint refuelling, as a link that fills in the form of that person. Everything is in the part
// after #, which a browser keeps to itself: the server learns of it only when it is saved.
const { isEuro } = require('../common/money');
const { shares } = require('./figures');

const PREFIX = '#share=';
const WAY = '1';
const ID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/**
 * An id made of another one and something to tell it apart with, always the
 * same for the same two. So a code that is read twice is one refuelling, and
 * a code that two people read is two.
 */
function mixed(id, with_) {
    const bytesOf = (text) => text.replaceAll('-', '').match(/../g).map((byte) => parseInt(byte, 16));
    const other = bytesOf(with_);
    const bytes = bytesOf(id).map((byte, position) => byte ^ other[position]);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;

    return bytes.map((byte) => byte.toString(16).padStart(2, '0')).join('').replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
}

const numbered = (position) => `00000000-0000-0000-0000-${position.toString(16).padStart(12, '0')}`;

/**
 * Everybody else at the pump who got something: { name, isBefore, litres, paid, link }.
 * Before the first own vehicle it is the one who was there already.
 */
function sharesToPassOn(stop, address) {
    const readings = stop.turns.map(({ reading }) => reading);
    const paid = shares({ readings, paid: stop.paid });
    const euros = shares({ readings, paid: stop.euros });
    const firstOwn = stop.turns.findIndex(({ vehicle }) => vehicle !== null);

    return stop.turns.flatMap((turn, position) => {
        const { litres } = paid[position];
        if (turn.vehicle !== null || litres === null) {
            return [];
        }
        const told = {
            id: mixed(stop.id, numbered(position + 1)),
            day: stop.day,
            time: stop.time,
            at: stop.latitude === null ? null : `${stop.latitude.toFixed(5)},${stop.longitude.toFixed(5)}`,
            l: litres,
            paid: paid[position].paid,
            in: stop.currency,
            euros: isEuro(stop.currency) ? null : euros[position].paid,
            km: turn.odometer,
            part: turn.full ? null : 1,
        };
        const parts = Object.entries(told).filter(([, value]) => value !== null).map(([name, value]) => `&${name}=${value}`);

        return [{ name: turn.name, isBefore: position < firstOwn, litres, paid: paid[position].paid, link: `${address}${PREFIX}${WAY}${parts.join('')}` }];
    });
}

// What such a link says, or null when it is not one that can be used. Anybody can write one, so nothing is taken on trust.
function readShare(hash, currencies) {
    if (!hash.startsWith(PREFIX)) {
        return null;
    }
    const told = new URLSearchParams(hash.slice(1));
    const number = (name, pattern = /^\d{1,10}(\.\d{1,2})?$/) => (pattern.test(told.get(name) ?? '') ? Number(told.get(name)) : null);
    const place = /^(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)$/.exec(told.get('at') ?? '');
    const day = /^\d{4}-\d{2}-\d{2}$/.test(told.get('day') ?? '') && new Date(`${told.get('day')}T12:00:00Z`).toJSON()?.startsWith(told.get('day')) ? told.get('day') : null;
    const currency = told.get('in');
    const litres = number('l');
    if (told.get('share') !== WAY || !ID.test(told.get('id') ?? '') || day === null || !litres || !currencies.includes(currency)) {
        return null;
    }

    return {
        id: told.get('id'),
        day,
        time: /^([01]\d|2[0-3]):[0-5]\d$/.test(told.get('time') ?? '') ? told.get('time') : null,
        latitude: place ? Number(place[1]) : null,
        longitude: place ? Number(place[2]) : null,
        litres,
        paid: number('paid'),
        currency,
        euros: number('euros'),
        odometer: number('km', /^\d{1,7}$/),
        full: told.get('part') !== '1',
    };
}

const stopOf = ({ id, litres, odometer, full, ...rest }, user, vehicle) => ({
    ...rest, id: mixed(id, user), comment: '', turns: [{ vehicle, name: '', odometer, reading: litres, full, follows: true }],
});

/**
 * The vehicle that was filled: with an odometer in the code, the one that
 * comes closest to it from below. Null leaves the choice to the form.
 */
function vehicleWith(odometer, vehicles) {
    const fitting = vehicles
        .map(({ id, figures }) => ({ id, driven: odometer - (figures.previous?.odometer ?? figures.purchase) }))
        .filter(({ driven }) => odometer !== null && driven >= 0);

    return fitting.sort((a, b) => a.driven - b.driven)[0]?.id ?? null;
}

module.exports = { PREFIX, mixed, readShare, sharesToPassOn, stopOf, vehicleWith };
