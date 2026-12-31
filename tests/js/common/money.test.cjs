const test = require('node:test');
const assert = require('node:assert/strict');

const { formatEuros, formatEurosPerLitre } = require('../../../assets/js/common/money');

// The same amounts as in tests/Unit/MoneyFormatTest.php: script and page agree.
test('formatEuros writes euros with cents, the way the pages do', () => {
    assert.equal(formatEuros(0), '0.00\u00A0€');
    assert.equal(formatEuros(14.5), '14.50\u00A0€');
    assert.equal(formatEuros(1234.5), '1,234.50\u00A0€');
    assert.equal(formatEuros(1234567.891), '1,234,567.89\u00A0€');
});

test('a price per litre has three decimals', () => {
    assert.equal(formatEurosPerLitre(18.23 / 12.4), '1.470\u00A0€');
});
