const test = require('node:test');
const assert = require('node:assert/strict');

const { formatNumber, parseNumber } = require('../../../assets/js/common/numbers');

test('writes numbers the way the pages do', () => {
    assert.equal(formatNumber(38671), '38,671');
    assert.equal(formatNumber(4.7876, 2), '4.79');
    assert.equal(formatNumber(1.4701, 3), '1.470');
});

test('reads a comma and a point as the start of the decimals', () => {
    assert.equal(parseNumber('12,40'), 12.4);
    assert.equal(parseNumber(' 12.4 '), 12.4);
    assert.equal(parseNumber('12,'), 12);
    assert.equal(parseNumber('38671'), 38671);
});

test('does not guess at anything else', () => {
    for (const text of ['', '   ', null, undefined, 'abc', '-5', '1,234.50', '12 l']) {
        assert.equal(parseNumber(text), null, String(text));
    }
});
