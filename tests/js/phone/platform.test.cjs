const test = require('node:test');
const assert = require('node:assert/strict');

const { platformOf } = require('../../../assets/js/phone/platform');

const SAFARI = 'AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1';

test('knows an iPhone and an iPad, which calls itself a Mac', () => {
    assert.equal(platformOf(`Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) ${SAFARI}`, 5), 'iphone');
    assert.equal(platformOf(`Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) ${SAFARI}`, 5), 'iphone');
});

test('knows Android', () => {
    assert.equal(platformOf('Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 Chrome/143.0.0.0 Mobile Safari/537.36', 5), 'android');
});

test('leaves both instructions on a computer', () => {
    assert.equal(platformOf(`Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) ${SAFARI}`, 0), null);
    assert.equal(platformOf('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/143.0.0.0 Safari/537.36', 10), null);
});
