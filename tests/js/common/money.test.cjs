const test = require('node:test');
const assert = require('node:assert/strict');

const { formatAmount, formatEuros, formatEurosPerLitre, formatPerLitre } = require('../../../assets/js/common/money');

// The same amounts as in tests/Unit/MoneyFormatTest.php: script and page agree.
test('formatEuros writes euros with cents, the way the pages do', () => {
    assert.equal(formatEuros(0), '0.00\u00A0€');
    assert.equal(formatEuros(14.5), '14.50\u00A0€');
    assert.equal(formatEuros(1234.5), '1,234.50\u00A0€');
    assert.equal(formatEuros(1234567.891), '1,234,567.89\u00A0€');
});

test('another currency has decimals only when there are some', () => {
    assert.equal(formatAmount(31.06, 'EUR'), '31.06\u00A0€');
    assert.equal(formatAmount(12400, 'HUF'), '12,400\u00A0HUF');
    assert.equal(formatAmount(45.5, 'CHF'), '45.50\u00A0CHF');
});

test('a price per litre in another currency stays short', () => {
    assert.equal(formatPerLitre(18.23 / 12.4, 'EUR'), '1.470\u00A0€');
    assert.equal(formatPerLitre(1.789, 'CHF'), '1.789\u00A0CHF');
    assert.equal(formatPerLitre(620.12, 'HUF'), '620.1\u00A0HUF');
});

test('a price per litre has three decimals', () => {
    assert.equal(formatEurosPerLitre(18.23 / 12.4), '1.470\u00A0€');
});
