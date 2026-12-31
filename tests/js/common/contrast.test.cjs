const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');

// What is read against what, in the light and in the dark theme. WCAG asks for 4.5 to 1.
const PAIRS = [
    ['--theme-body-text', '--theme-surface'],
    ['--theme-muted', '--theme-surface'],
    ['--theme-muted', '--theme-surface-soft'],
    ['--theme-muted', '--theme-surface-muted'],
    ['--theme-link', '--theme-surface'],
    ['--theme-action-contrast', '--theme-action'],
    ['--theme-action-contrast', '--theme-action-hover'],
    ['--theme-danger', '--theme-surface'],
    ['--theme-danger', '--theme-danger-soft', '--theme-surface'],
    ['--theme-danger', '--theme-danger-soft', '--theme-surface-soft'],
    ['--theme-success', '--theme-success-soft', '--theme-surface-soft'],
    ['--theme-accent', '--theme-accent-soft', '--theme-surface-soft'],
];

const scss = readFileSync(join(__dirname, '../../../assets/scss/app.scss'), 'utf8');

function variables(selector) {
    const start = scss.indexOf(`${selector} {`);
    assert.notEqual(start, -1, `${selector} is missing`);
    const block = scss.slice(start, scss.indexOf('\n}', start));

    return Object.fromEntries([...block.matchAll(/(--theme-[a-z-]+):\s*([^;]+);/g)].map(([, name, value]) => [name, value.trim()]));
}

function colour(value) {
    const hex = /^#([0-9a-f]{6})$/i.exec(value);
    if (hex) {
        return [0, 2, 4].map((at) => parseInt(hex[1].slice(at, at + 2), 16)).concat(1);
    }
    const rgba = /^rgba\((\d+), (\d+), (\d+), ([\d.]+)\)$/.exec(value);
    assert.ok(rgba, `Cannot read the colour ${value}`);

    return rgba.slice(1).map(Number);
}

const over = (top, bottom) => [0, 1, 2].map((i) => top[i] * top[3] + bottom[i] * (1 - top[3])).concat(1);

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
    for (const [text, ...grounds] of PAIRS) {
        test(`${text} is readable on ${grounds.join(' over ')} in the ${theme} theme`, () => {
            const ground = grounds.map((name) => colour(values[name])).reduceRight((bottom, top) => over(top, bottom));
            const ratio = contrast(colour(values[text]), ground);

            assert.ok(ratio >= 4.5, `${ratio.toFixed(2)} to 1`);
        });
    }
}
