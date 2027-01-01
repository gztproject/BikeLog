// What a refuelling comes to while it is being typed in. The figures of the vehicle come from App\Refueling\PumpFigures.

// Whether the refuelling comes right after the previous one the form knows of.
function followsOnPrevious(vehicle, day) {
    if (vehicle.onlyOn) {
        return day === vehicle.onlyOn;
    }

    return !vehicle.previous || !day || day >= vehicle.previous.day;
}

// Whether the refuelling right before this one has no figures yet, or does not fit.
const isOneWaitingBefore = (vehicle, day) => Boolean(vehicle.waits) && (!day || day >= vehicle.waits);

// The reading the distance is counted from, or null when it is not known here.
function startOfTrip(vehicle, day, previousIsRecorded) {
    if (!previousIsRecorded || !followsOnPrevious(vehicle, day) || isOneWaitingBefore(vehicle, day)) {
        return null;
    }

    return vehicle.previous ? vehicle.previous.odometer : vehicle.purchase ?? null;
}

// The lowest reading that can be right. A correction is judged by the server: it depends on the entries around it. One that
// waited to be corrected can be the earlier of two on its day.
function lowestOdometer(vehicle, day, isLate = false) {
    if (vehicle.onlyOn) {
        return null;
    }

    return vehicle.previous && followsOnPrevious(vehicle, day) && !(isLate && day === vehicle.previous.day)
        ? Math.max(vehicle.purchase, vehicle.previous.odometer)
        : vehicle.purchase;
}

/**
 * The consumption in l/100 km and the price per litre, each null while it is
 * not known, and a word about the consumption. It is measured from one full
 * tank to the next, like Refueling::getConsumption() does when it is saved.
 *   notFull  not filled to the top, which measures nothing
 *   partial  the same, and its litres count with the next full tank
 *   later    another day: the server knows which refuelling comes before it
 *   first    there is no full tank to measure from yet
 *   missing  the one before was not recorded, or waits for its figures
 *   little   too little fuel to compare with the average
 *   below, equal, above   compared with the average
 */
function reckon(vehicle, { day, odometer, litres, paid, full, previousIsRecorded }) {
    const pricePerLitre = litres > 0 && paid !== null ? paid / litres : null;
    const without = (verdict) => ({ consumption: null, pricePerLitre, verdict });
    const isNext = followsOnPrevious(vehicle, day);
    const isOneWaiting = isOneWaitingBefore(vehicle, day);

    if (!full) {
        return without(isNext && previousIsRecorded && !isOneWaiting && vehicle.lastFull ? 'partial' : 'notFull');
    }
    if (!isNext) {
        return without('later');
    }
    if (isOneWaiting || (vehicle.previous && !previousIsRecorded)) {
        return without('missing');
    }
    if (!vehicle.lastFull) {
        return without('first');
    }

    const distance = odometer === null ? 0 : odometer - vehicle.lastFull.odometer;
    if (!(distance > 0) || !(litres > 0)) {
        return without(null);
    }

    const used = vehicle.lastFull.litresSince + litres;
    const consumption = used / (distance / 100);
    if (used < vehicle.leastFuel) {
        return { consumption, pricePerLitre, verdict: 'little' };
    }
    if (vehicle.average === null) {
        return { consumption, pricePerLitre, verdict: null };
    }

    const difference = Math.round(consumption * 100) - Math.round(vehicle.average * 100);

    return { consumption, pricePerLitre, verdict: difference < 0 ? 'below' : difference > 0 ? 'above' : 'equal' };
}

const hundredths = (value) => Math.round(value * 100);

/**
 * What each vehicle got when several were filled one after another and the
 * pump went on counting: from what it showed after each of them, and what it
 * showed to pay at the end. The litres are null while they are not known or
 * cannot be right, and the amounts until all litres are right.
 * App\PumpStop\PumpShares works out the same when it is saved.
 */
function shares({ readings, paid }) {
    const shown = readings.map((reading) => (reading === null ? null : hundredths(reading)));
    const litres = shown.map((reading, position) => {
        const before = position === 0 ? 0 : shown[position - 1];

        return reading === null || before === null || reading <= before ? null : reading - before;
    });
    const total = shown.at(-1);
    const isKnown = paid !== null && !litres.includes(null);
    const until = (reading) => Math.floor((2 * hundredths(paid) * reading + total) / (2 * total));

    return litres.map((share, position) => ({
        litres: share === null ? null : share / 100,
        paid: isKnown ? (until(shown[position]) - until(position === 0 ? 0 : shown[position - 1])) / 100 : null,
    }));
}

// The same for one vehicle when somebody filled before it. Nobody did when the pump began at zero.
function ownShare({ before, litres, paid }) {
    return shares({ readings: before === 0 ? [litres] : [before, litres], paid }).at(-1);
}

module.exports = { lowestOdometer, ownShare, reckon, shares, startOfTrip };
