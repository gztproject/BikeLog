const test = require('node:test');
const assert = require('node:assert/strict');

const { startsTicked } = require('../../../assets/js/common/rememberMe');

test('starts ticked on a phone only', () => {
    assert.equal(startsTicked(null, true), true);
    assert.equal(startsTicked(null, false), false);
});

test('keeps what was chosen when the sign-in page comes back', () => {
    assert.equal(startsTicked('no', true), false);
    assert.equal(startsTicked('yes', false), true);
});
