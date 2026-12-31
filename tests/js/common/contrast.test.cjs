const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

// What is read against what, in the light and in the dark theme. WCAG asks for 4.5 to 1.
const PAIRS = [
    ['--theme-text', '--theme-ground'],
    ['--theme-text', '--theme-tint'],
    ['--theme-soft', '--theme-ground'],
    ['--theme-soft', '--theme-tint'],
    ['--theme-on-strong', '--theme-strong'],
    ['--theme-on-strong', '--theme-strong-hover'],
    ['--theme-success', '--theme-ground'],
    ['--theme-success', '--theme-tint'],
    ['--theme-danger', '--theme-ground'],
    ['--theme-danger', '--theme-tint'],
    ['--theme-danger', '--theme-danger-ground'],
    ['--theme-on-danger', '--theme-danger-fill'],
    ['--theme-on-danger', '--theme-danger-fill-hover'],
    ['--theme-on-soon', '--theme-soon'],
    ['--theme-on-over', '--theme-over'],
];

// The outline of a field or a sign has to be seen, not read: 3 to 1.
const OUTLINES = [
    ['--theme-edge', '--theme-ground'],
    ['--theme-edge', '--theme-tint'],
    ['--theme-over-edge', '--theme-ground'],
    ['--theme-over-edge', '--theme-over'],
];

const scss = readFileSync(join(__dirname, '../../../assets/scss/_tokens.scss'), 'utf8');

function variables(selector) {
    const start = scss.indexOf(`${selector} {`);
    assert.notEqual(start, -1, `${selector} is missing`);
    const block = scss.slice(start, scss.indexOf('\n}', start));

    return Object.fromEntries([...block.matchAll(/(--theme-[a-z-]+):\s*([^;]+);/g)].map(([, name, value]) => [name, value.trim()]));
}

function colour(value) {
    const hex = /^#([0-9a-f]{6})$/i.exec(value);
    assert.ok(hex, `Cannot read the colour ${value}`);

    return [0, 2, 4].map((at) => parseInt(hex[1].slice(at, at + 2), 16));
}

function luminance(rgb) {
    const [r, g, b] = rgb.map((channel) => {
        const value = channel / 255;

        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrast(a, b) {
    const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);

    return (light + 0.05) / (dark + 0.05);
}

const light = variables(':root');
const dark = { ...light, ...variables(":root[data-theme='dark']") };

for (const [theme, values] of Object.entries({ light, dark })) {
    for (const [pairs, least] of [[PAIRS, 4.5], [OUTLINES, 3]]) {
        for (const [front, back] of pairs) {
            test(`${front} stands out from ${back} in the ${theme} theme`, () => {
                const ratio = contrast(colour(values[front]), colour(values[back]));

                assert.ok(ratio >= least, `${ratio.toFixed(2)} to 1`);
            });
        }
    }
}
