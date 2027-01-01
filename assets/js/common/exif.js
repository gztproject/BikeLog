// When and where a photo was taken, as the camera wrote it into the file (Exif in a JPEG). The phone often leaves the place
// out when a page asks for a photo. Null when nothing can be read.
const DATE_TAKEN = 0x9003;
const DETAILS = 0x8769;
const PLACE = 0x8825;

function readExif(buffer) {
    try {
        const view = new DataView(buffer);
        const start = findExif(view);

        return start === null ? null : read(view, start);
    } catch (error) {
        // Cut off, or not what it says it is.
        return null;
    }
}

// A JPEG is a row of parts, each with its length. The picture itself comes last.
function findExif(view) {
    if (view.getUint16(0) !== 0xffd8) {
        return null;
    }
    for (let at = 2; at + 4 <= view.byteLength && view.getUint8(at) === 0xff && view.getUint8(at + 1) !== 0xda; at += 2 + view.getUint16(at + 2)) {
        if (view.getUint8(at + 1) === 0xe1 && view.getUint32(at + 4) === 0x45786966) {
            return at + 10;
        }
    }

    return null;
}

function read(view, start) {
    const isLittle = view.getUint16(start) === 0x4949;
    const short = (at) => view.getUint16(start + at, isLittle);
    const long = (at) => view.getUint32(start + at, isLittle);

    // A list of values by their number: { count, at }, where at is the place of the value.
    const list = (from) => new Map(from === undefined ? [] : Array.from({ length: short(from) }, (_, position) => {
        const entry = from + 2 + position * 12;
        const size = { 2: 1, 3: 2, 4: 4, 5: 8 }[short(entry + 2)] ?? 1;
        const count = long(entry + 4);

        return [short(entry), { count, at: size * count > 4 ? long(entry + 8) : entry + 8 }];
    }));
    const text = (value) => (value ? String.fromCharCode(...Array.from({ length: value.count }, (_, position) => view.getUint8(start + value.at + position))).replace(/\0.*$/, '') : '');
    const numberAt = (at) => long(at) / long(at + 4);
    const degrees = (value, direction, negative) => {
        if (!value || value.count !== 3) {
            return null;
        }
        const size = numberAt(value.at) + numberAt(value.at + 8) / 60 + (numberAt(value.at + 16) || 0) / 3600;

        return Number.isFinite(size) ? (text(direction) === negative ? -size : size) : null;
    };

    const main = list(long(4));
    const details = list(main.has(DETAILS) ? long(main.get(DETAILS).at) : undefined);
    const place = list(main.has(PLACE) ? long(main.get(PLACE).at) : undefined);
    const taken = /^(\d{4}):(\d{2}):(\d{2}) (\d{2}:\d{2})/.exec(text(details.get(DATE_TAKEN)));
    const latitude = degrees(place.get(2), place.get(1), 'S');
    const longitude = degrees(place.get(4), place.get(3), 'W');
    const isPlace = latitude !== null && longitude !== null && !(latitude === 0 && longitude === 0);

    return {
        day: taken && taken[1] !== '0000' ? taken.slice(1, 4).join('-') : null,
        time: taken && taken[1] !== '0000' ? taken[4] : null,
        latitude: isPlace ? latitude : null,
        longitude: isPlace ? longitude : null,
    };
}

module.exports = { readExif };
