// Draws a text as a QR code (ISO/IEC 18004), here in the browser, so that it also works without a connection. Only what a
// link needs: bytes, correction level M, and up to 412 of them.

// For each version: correction words per block, then blocks and their data words, and a second kind of blocks.
const BLOCKS = [
    [10, 1, 16], [16, 1, 28], [26, 1, 44], [18, 2, 32], [24, 2, 43], [16, 4, 27], [18, 4, 31], [22, 2, 38, 2, 39],
    [22, 3, 36, 2, 37], [26, 4, 43, 1, 44], [30, 1, 50, 4, 51], [22, 6, 36, 2, 37], [22, 8, 37, 1, 38], [24, 4, 40, 5, 41], [24, 5, 41, 5, 42],
];
const ALIGNMENT = [
    [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42],
    [6, 26, 46], [6, 28, 50], [6, 30, 54], [6, 32, 58], [6, 34, 62], [6, 26, 46, 66], [6, 26, 48, 70],
];
const MASKS = [
    (x, y) => (x + y) % 2,
    (x, y) => y % 2,
    (x) => x % 3,
    (x, y) => (x + y) % 3,
    (x, y) => (Math.floor(y / 2) + Math.floor(x / 3)) % 2,
    (x, y) => ((x * y) % 2) + ((x * y) % 3),
    (x, y) => (((x * y) % 2) + ((x * y) % 3)) % 2,
    (x, y) => (((x + y) % 2) + ((x * y) % 3)) % 2,
];

// Arithmetic in the field the correction words are made in.
const POWERS = [];
const LOGARITHMS = [];
for (let exponent = 0, value = 1; exponent < 255; exponent += 1) {
    POWERS[exponent] = value;
    LOGARITHMS[value] = exponent;
    value = value < 128 ? value * 2 : (value * 2) ^ 0x11d;
}
const multiply = (a, b) => (a === 0 || b === 0 ? 0 : POWERS[(LOGARITHMS[a] + LOGARITHMS[b]) % 255]);

const blocksOf = ([, count, words, moreCount = 0, moreWords = 0]) => [...Array(count).fill(words), ...Array(moreCount).fill(moreWords)];
const sum = (numbers) => numbers.reduce((total, number) => total + number, 0);

function correctionWords(data, count) {
    let generator = [1];
    for (let root = 0; root < count; root += 1) {
        generator = [...generator, 0].map((factor, position) => factor ^ multiply(generator[position - 1] ?? 0, POWERS[root]));
    }
    const rest = [...data, ...Array(count).fill(0)];
    data.forEach((_, position) => {
        const factor = rest[position];
        generator.forEach((part, offset) => {
            rest[position + offset] ^= multiply(part, factor);
        });
    });

    return rest.slice(data.length);
}

// The bytes of the text with their length, filled up, cut into blocks, and woven together with the correction words.
function wordsOf(bytes, version) {
    const layout = BLOCKS[version - 1];
    const sizes = blocksOf(layout);
    const room = sum(sizes) * 8;
    const bits = [];
    const push = (value, length) => {
        for (let bit = length - 1; bit >= 0; bit -= 1) {
            bits.push((value >> bit) & 1);
        }
    };

    push(0b0100, 4);
    push(bytes.length, version < 10 ? 8 : 16);
    bytes.forEach((byte) => push(byte, 8));
    push(0, Math.min(4, room - bits.length));
    push(0, (8 - (bits.length % 8)) % 8);
    for (let filler = 0xec; bits.length < room; filler ^= 0xec ^ 0x11) {
        push(filler, 8);
    }

    const words = Array.from({ length: room / 8 }, (_, word) => bits.slice(word * 8, word * 8 + 8).reduce((value, bit) => value * 2 + bit, 0));
    let at = 0;
    const data = sizes.map((size) => words.slice(at, at += size));
    const correction = data.map((block) => correctionWords(block, layout[0]));
    const weave = (blocks) => Array.from({ length: Math.max(...blocks.map((block) => block.length)) }, (_, position) => blocks.map((block) => block[position])).flat().filter((word) => word !== undefined);

    return [...weave(data), ...weave(correction)];
}

// A number followed by what is left when it is divided, which makes it readable when a part is damaged.
function withCheck(value, divisor, length) {
    let rest = value << length;
    for (let bit = Math.floor(Math.log2(rest || 1)); bit >= length; bit -= 1) {
        if ((rest >> bit) & 1) {
            rest ^= divisor << (bit - length);
        }
    }

    return (value << length) | rest;
}

// The parts that are the same in every code of this size. Null is where the words go.
function emptyCode(version) {
    const size = version * 4 + 17;
    const code = Array.from({ length: size }, () => Array(size).fill(null));
    const square = (left, top, width, isDark) => {
        for (let y = 0; y < width; y += 1) {
            for (let x = 0; x < width; x += 1) {
                if (code[top + y]?.[left + x] !== undefined) {
                    code[top + y][left + x] = isDark(x, y);
                }
            }
        }
    };
    const ring = (x, y, middle) => Math.max(Math.abs(x - middle), Math.abs(y - middle));

    for (const [left, top] of [[0, 0], [size - 7, 0], [0, size - 7]]) {
        square(left - 1, top - 1, 9, (x, y) => ring(x, y, 4) !== 2 && ring(x, y, 4) !== 4);
    }
    const places = ALIGNMENT[version - 1];
    const last = places.length - 1;
    places.forEach((top, row) => places.forEach((left, column) => {
        // Three corners have the large squares.
        if (!((row === 0 && column === 0) || (row === 0 && column === last) || (row === last && column === 0))) {
            square(left - 2, top - 2, 5, (x, y) => ring(x, y, 2) !== 1);
        }
    }));
    for (let at = 8; at < size - 8; at += 1) {
        code[6][at] = at % 2 === 0;
        code[at][6] = at % 2 === 0;
    }
    if (version >= 7) {
        const number = withCheck(version, 0x1f25, 12);
        for (let bit = 0; bit < 18; bit += 1) {
            const isDark = ((number >> bit) & 1) === 1;
            code[Math.floor(bit / 3)][size - 11 + (bit % 3)] = isDark;
            code[size - 11 + (bit % 3)][Math.floor(bit / 3)] = isDark;
        }
    }

    return writeMask(code, 0);
}

// Which mask is used. Level M is 00 in front of it.
function writeMask(code, mask) {
    const size = code.length;
    const number = withCheck(mask, 0x537, 10) ^ 0x5412;
    for (let bit = 0; bit < 15; bit += 1) {
        const isDark = ((number >> bit) & 1) === 1;
        code[bit < 6 ? bit : bit < 8 ? bit + 1 : size - 15 + bit][8] = isDark;
        code[8][bit < 8 ? size - 1 - bit : bit < 9 ? 7 : 14 - bit] = isDark;
    }
    code[size - 8][8] = true;

    return code;
}

// From the lower right corner up and down in pairs of columns, past the column with the dotted line.
function writeWords(code, words, mask) {
    const size = code.length;
    const written = code.map((row) => [...row]);
    let bit = 0;
    for (let right = size - 1; right > 0; right -= 2) {
        const column = right <= 6 ? right - 1 : right;
        const isUp = Math.floor((size - 1 - right) / 2) % 2 === 0;
        for (let step = 0; step < size; step += 1) {
            const y = isUp ? size - 1 - step : step;
            for (const x of [column, column - 1]) {
                if (code[y][x] === null) {
                    const isDark = (((words[bit >> 3] ?? 0) >> (7 - (bit & 7))) & 1) === 1;
                    written[y][x] = isDark !== (MASKS[mask](x, y) === 0);
                    bit += 1;
                }
            }
        }
    }

    return writeMask(written, mask);
}

// How hard a code is to read. The mask that makes it easiest is used.
function penaltyOf(code) {
    const size = code.length;
    const lines = [...code, ...code.map((_, x) => code.map((row) => row[x]))].map((line) => line.map((isDark) => (isDark ? '1' : '0')).join(''));
    const runs = sum(lines.flatMap((line) => line.match(/0{5,}|1{5,}/g) ?? []).map((run) => run.length - 2));
    const corners = sum(lines.map((line) => line.match(/(?=10111010000|00001011101)/g)?.length ?? 0)) * 40;
    let squares = 0;
    for (let y = 1; y < size; y += 1) {
        for (let x = 1; x < size; x += 1) {
            squares += code[y][x] === code[y - 1][x] && code[y][x] === code[y][x - 1] && code[y][x] === code[y - 1][x - 1] ? 3 : 0;
        }
    }
    const dark = code.flat().filter(Boolean).length / (size * size);

    return runs + corners + squares + Math.floor(Math.abs(dark * 100 - 50) / 5) * 10;
}

// Rows of true for dark and false for light.
function encode(text) {
    const bytes = [...new TextEncoder().encode(text)];
    const version = BLOCKS.findIndex((layout, index) => bytes.length <= sum(blocksOf(layout)) - (index < 9 ? 2 : 3)) + 1;
    if (version === 0) {
        throw new RangeError('The text is too long for a code.');
    }
    const empty = emptyCode(version);
    const words = wordsOf(bytes, version);

    return MASKS.map((_, mask) => writeWords(empty, words, mask)).reduce((best, code) => (penaltyOf(code) < penaltyOf(best) ? code : best));
}

// The code as a picture, with the white edge that a camera needs around it.
function drawCode(text, label) {
    const EDGE = 4;
    const code = encode(text);
    const size = code.length + 2 * EDGE;
    const picture = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const ground = document.createElementNS(picture.namespaceURI, 'rect');
    const squares = document.createElementNS(picture.namespaceURI, 'path');

    picture.setAttribute('viewBox', `0 0 ${size} ${size}`);
    picture.setAttribute('role', 'img');
    picture.setAttribute('aria-label', label);
    picture.setAttribute('shape-rendering', 'crispEdges');
    ground.setAttribute('width', size);
    ground.setAttribute('height', size);
    ground.setAttribute('fill', '#fff');
    squares.setAttribute('fill', '#000');
    squares.setAttribute('d', code.flatMap((row, y) => row.map((isDark, x) => (isDark ? `M${x + EDGE} ${y + EDGE}h1v1h-1z` : ''))).join(''));
    picture.append(ground, squares);

    return picture;
}

module.exports = { drawCode, encode };
