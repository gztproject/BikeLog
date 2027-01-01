const test = require('node:test');
const assert = require('node:assert/strict');

const { encode } = require('../../../assets/js/common/qr');
// Made with another program (python-qrcode), and read with ZBar.
const codes = require('../../Fixtures/qr-codes.json');

const rowsOf = (code) => code.map((row) => row.map(Number).join(''));

test('the codes are those that another program makes', () => {
    for (const { text, rows } of codes) {
        assert.deepEqual(rowsOf(encode(text)), rows, text);
    }
});

test('a longer text makes a larger code, and one that does not fit makes none', () => {
    assert.equal(encode('a'.repeat(14)).length, 21);
    assert.equal(encode('a'.repeat(15)).length, 25);
    assert.equal(encode('a'.repeat(412)).length, 77);
    assert.throws(() => encode('a'.repeat(413)), RangeError);
});
