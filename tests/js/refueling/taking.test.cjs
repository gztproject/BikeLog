const test = require('node:test');
const assert = require('node:assert/strict');

const { whenAndWhere } = require('../../../assets/js/refueling/taking');

const HERE = { latitude: 46.1, longitude: 14.5 };
const photo = (day, time, more = {}) => ({ day, time, latitude: null, longitude: null, isFromCamera: false, ...more });

test('photos from the camera were taken here and now', () => {
    const photos = [photo('2027-01-02', '14:05', { isFromCamera: true }), photo('2027-01-02', '14:06', { isFromCamera: true })];

    assert.deepEqual(whenAndWhere(photos, HERE), { day: '2027-01-02', time: '14:05', ...HERE });
});

test('photos from the gallery were taken when and where they say, not where they are chosen', () => {
    const photos = [photo('2026-12-28', '18:40'), photo('2026-12-28', '18:35', { latitude: 45.8, longitude: 15.9 })];

    assert.deepEqual(whenAndWhere(photos, HERE), { day: '2026-12-28', time: '18:35', latitude: 45.8, longitude: 15.9 });
    assert.deepEqual(whenAndWhere(photos.slice(0, 1), HERE), { day: '2026-12-28', time: '18:40', latitude: null, longitude: null });
});
