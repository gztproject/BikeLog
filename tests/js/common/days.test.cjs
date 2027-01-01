const test = require('node:test');
const assert = require('node:assert/strict');

const { dayOf, endOfDay, formatDay, parseDay, startOfDay } = require('../../../assets/js/common/days');

test('reads a day the way it is written, and nothing that is not a day', () => {
    assert.equal(parseDay('31. 12. 2026'), '2026-12-31');
    for (const text of ['05.01.2026', '5.1.2026', '5.1. 2026', ' 5. 1. 2026 ', '5. 1. 2026.', '5. 1. 26', '05.01.26']) {
        assert.equal(parseDay(text), '2026-01-05', text);
    }
    assert.equal(parseDay('5. 1. 98'), '1998-01-05');
    for (const text of ['', null, '31. 2. 2026', '1. 13. 2026', '2026-12-31', '31. 12.', '1. 5. 202', '5/1/2026']) {
        assert.equal(parseDay(text), null, String(text));
    }
});

test('writes a day the way the pages do', () => {
    assert.equal(formatDay('2026-12-31'), '31. 12. 2026');
    assert.equal(formatDay('2026-01-05'), '5. 1. 2026');
});

test('a day begins and ends on the clock of the browser', () => {
    for (const day of ['2026-01-01', '2026-03-29', '2026-10-25', '2026-12-31']) {
        const [first, last] = [startOfDay(day), endOfDay(day)].map((seconds) => new Date(seconds * 1000));

        assert.deepEqual([dayOf(first), first.getHours(), first.getMinutes()], [day, 0, 0]);
        assert.deepEqual([dayOf(last), last.getHours(), last.getMinutes(), last.getSeconds()], [day, 23, 59, 59]);
    }
});
