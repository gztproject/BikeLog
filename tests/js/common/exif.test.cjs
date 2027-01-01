const test = require('node:test');
const assert = require('node:assert/strict');

const { readExif } = require('../../../assets/js/common/exif');
const photos = require('../../Fixtures/photos.json');

const bytesOf = (name) => new Uint8Array(Buffer.from(photos[name], 'base64')).buffer;
const rounded = (value) => value && { ...value, latitude: Number(value.latitude?.toFixed(5)), longitude: Number(value.longitude?.toFixed(5)) };

test('a photo says when and where it was taken', () => {
    assert.deepEqual(rounded(readExif(bytesOf('timeAndPlace'))), { day: '2026-12-28', time: '14:05', latitude: 46.05689, longitude: 14.50575 });
    assert.deepEqual(rounded(readExif(bytesOf('southWest'))), { day: '2026-12-28', time: '14:05', latitude: -33.85, longitude: -70.66667 });
});

test('a phone can leave the place out', () => {
    assert.deepEqual(readExif(bytesOf('timeOnly')), { day: '2026-12-28', time: '14:05', latitude: null, longitude: null });
});

test('a photo that says nothing, one that is cut off, and something else', () => {
    assert.equal(readExif(bytesOf('nothing')), null);
    for (const length of [0, 1, 20, 40, 80]) {
        assert.doesNotThrow(() => readExif(bytesOf('timeAndPlace').slice(0, length)));
    }
    assert.equal(readExif(new TextEncoder().encode('This is not a photo at all.').buffer), null);
});
