// What a refuelling comes to while it is being typed in. The figures of the vehicle come from App\Refueling\PumpFigures.

// 31. 12. 2026 as 2026-12-31, so that days can be compared; null when it is not a date.
function parseDay(text) {
    const [, day, month, year] = /^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\s*$/.exec(text ?? '') ?? [];
    if (!year) {
        return null;
    }
    const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));

    return date.getUTCMonth() === Number(month) - 1 ? date.toISOString().slice(0, 10) : null;
}

// Whether the refuelling comes right after the previous one the form knows of.
function followsOnPrevious(vehicle, day) {
    if (vehicle.onlyOn) {
        return day === vehicle.onlyOn;
    }

    return !vehicle.previous || !day || day >= vehicle.previous.day;
}

// The reading the distance is counted from, or null when it is not known here.
function startOfTrip(vehicle, day, previousIsRecorded) {
    if (!previousIsRecorded || !followsOnPrevious(vehicle, day)) {
        return null;
    }

    return vehicle.previous ? vehicle.previous.odometer : vehicle.purchase ?? null;
}

// The lowest reading that can be right. A correction is judged by the server: it depends on the entries around it.
function lowestOdometer(vehicle, day) {
    if (vehicle.onlyOn) {
        return null;
    }

    return vehicle.previous && followsOnPrevious(vehicle, day)
        ? Math.max(vehicle.purchase, vehicle.previous.odometer)
        : vehicle.purchase;
}

/**
 * The consumption in l/100 km and the price per litre, each null while it is
 * not known, and a word about the consumption:
 *   later    another day: the server knows which refuelling comes before it
 *   first    nothing to measure from yet
 *   missing  the one before was not recorded
 *   partial  too little fuel, or not filled to the top, to count towards the average
 *   below, equal, above   compared with the average
 */
function reckon(vehicle, { day, odometer, litres, paid, full, previousIsRecorded }) {
    const pricePerLitre = litres > 0 && paid !== null ? paid / litres : null;
    const without = (verdict) => ({ consumption: null, pricePerLitre, verdict });

    if (!followsOnPrevious(vehicle, day)) {
        return without('later');
    }
    if (!vehicle.previous) {
        return without('first');
    }
    if (!previousIsRecorded) {
        return without('missing');
    }

    const distance = odometer === null ? 0 : odometer - vehicle.previous.odometer;
    if (!(distance > 0) || !(litres > 0)) {
        return without(null);
    }

    const consumption = litres / (distance / 100);
    if (!full || litres < vehicle.leastFuel) {
        return { consumption, pricePerLitre, verdict: 'partial' };
    }
    if (vehicle.average === null) {
        return { consumption, pricePerLitre, verdict: null };
    }

    const difference = Math.round(consumption * 100) - Math.round(vehicle.average * 100);

    return { consumption, pricePerLitre, verdict: difference < 0 ? 'below' : difference > 0 ? 'above' : 'equal' };
}

module.exports = { lowestOdometer, parseDay, reckon, startOfTrip };
