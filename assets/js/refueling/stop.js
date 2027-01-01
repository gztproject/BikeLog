// A stop at a pump the way it is sent and kept (App\PumpStop\PumpStopJson):
//   { id, day, time, latitude, longitude, paid, currency, euros, comment, turns }
// The turns are the vehicles in the order they were filled: { vehicle, name, odometer, reading, full, follows }. The
// reading is what the pump showed after that vehicle, in litres from the beginning. Without a vehicle it is somebody else's.

// crypto.randomUUID() is there with HTTPS only.
function newId() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const digits = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');

    return digits.replace(/^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5');
}

function timeOf(date) {
    return [date.getHours(), date.getMinutes()].map((part) => String(part).padStart(2, '0')).join(':');
}

const inOrder = (stops) => [...stops].sort((a, b) => `${a.day} ${a.time ?? ''}`.localeCompare(`${b.day} ${b.time ?? ''}`));

const litresOf = (stop, position) => Math.round(((stop.turns[position].reading ?? 0) - (stop.turns[position - 1]?.reading ?? 0)) * 100) / 100;

/**
 * What the form knows of a vehicle (App\Refueling\PumpFigures), as it will be
 * once the stops that are still on the phone are recorded.
 */
function figuresAfter(figures, vehicle, stops) {
    return inOrder(stops).reduce((known, stop) => stop.turns.reduce((before, turn, position) => {
        const isEarlier = before.previous && (stop.day < before.previous.day || (stop.day === before.previous.day && turn.odometer !== null && turn.odometer < before.previous.odometer));
        if (turn.vehicle !== vehicle || isEarlier) {
            return before;
        }
        if (turn.odometer === null) {
            return { ...before, waits: before.waits ?? stop.day };
        }
        const measuredFrom = turn.follows && !before.waits && before.lastFull
            ? { ...before.lastFull, litresSince: Math.round((before.lastFull.litresSince + litresOf(stop, position)) * 100) / 100 }
            : null;

        return {
            ...before,
            previous: { odometer: turn.odometer, day: stop.day },
            // The next one is measured from this one, whatever waits before it.
            waits: null,
            lastFull: turn.full ? { odometer: turn.odometer, litresSince: 0 } : measuredFrom,
        };
    }, known), figures);
}

/**
 * The currencies to choose from, in the order the server puts them
 * (App\Refueling\Currencies), as it will be once the stops that are still on
 * the phone are recorded: the one that was paid with last comes first.
 */
function currenciesAfter(currencies, stops) {
    const used = inOrder(stops).filter(({ paid }) => paid !== null).map(({ currency }) => currency).reverse();

    return [...new Set([...used, ...currencies])];
}

/**
 * Somebody who was there before, of whom only the reading is known, and those
 * the form is about: { before, there }.
 */
function splitTurns(turns) {
    const [first] = turns;
    const isBefore = turns.length > 1 && first.vehicle === null && first.name === '' && first.odometer === null && first.full;

    return { before: isBefore ? first : null, there: isBefore ? turns.slice(1) : turns };
}

/**
 * Who was at the pump the last time (App\PumpStop\LastVehicles), as it will be
 * once the stops that are still on the phone are recorded. One that waits for
 * its figures may have had more vehicles than it says.
 */
function lastAfter(last, stops) {
    const stop = inOrder(stops).filter(({ turns }) => turns.some(({ reading }) => reading !== null)).at(-1);

    return stop ? splitTurns(stop.turns).there.map(({ vehicle, name }) => ({ vehicle, name })) : last;
}

module.exports = { currenciesAfter, figuresAfter, lastAfter, litresOf, newId, splitTurns, timeOf };
