const test = require('node:test');
const assert = require('node:assert/strict');
const { fitInto, nameAsJpeg } = require('../../../assets/js/common/photos');

test('a large photo fits into the longest side and keeps its shape', () => {
    assert.deepEqual(fitInto(4032, 3024), { width: 2000, height: 1500 });
    assert.deepEqual(fitInto(3024, 4032), { width: 1500, height: 2000 });
});

test('a small photo stays as large as it is', () => {
    assert.deepEqual(fitInto(800, 600), { width: 800, height: 600 });
});

test('a long narrow photo never disappears', () => {
    assert.deepEqual(fitInto(30000, 3), { width: 2000, height: 1 });
});

test('a photo that was drawn anew is called a JPEG', () => {
    assert.equal(nameAsJpeg('receipt.png'), 'receipt.jpg');
    assert.equal(nameAsJpeg('1. 12. 2026.webp'), '1. 12. 2026.jpg');
    assert.equal(nameAsJpeg('photo'), 'photo.jpg');
    assert.equal(nameAsJpeg('.png'), 'photo.jpg');
});
