const test = require('node:test');
const assert = require('node:assert/strict');

const { staysHere } = require('../../../assets/js/common/offline');

test('a form with something typed in is not sent without a signal', () => {
    assert.equal(staysHere({ method: 'post' }, false), true);
    assert.equal(staysHere({ method: 'post' }, true), false);
});

test('a filter of a list may go: it gets the page that says there is no connection', () => {
    assert.equal(staysHere({ method: 'get' }, false), false);
});
