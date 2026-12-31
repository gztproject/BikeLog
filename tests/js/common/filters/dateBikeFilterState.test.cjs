const test = require('node:test');
const assert = require('node:assert/strict');

const { endOfDay, startOfDay } = require('../../../../assets/js/common/days');
const {
    buildFilterUrl,
    parseFilterState,
    periodOfDays,
    periodOfYear,
} = require('../../../../assets/js/common/filters/dateBikeFilterState');

test('parseFilterState reads bike, year and unix timestamps from the query string', () => {
    assert.deepEqual(
        parseFilterState('?bike=abc123&year=2024&dateFrom=1711843200&dateTo=1714521599'),
        {
            bike: 'abc123',
            year: '2024',
            dateFrom: 1711843200,
            dateTo: 1714521599,
        }
    );
});

test('parseFilterState ignores empty and invalid numeric values', () => {
    assert.deepEqual(parseFilterState('?bike=&dateFrom=oops&dateTo='), {
        bike: '',
        year: undefined,
        dateFrom: undefined,
        dateTo: undefined,
    });
});

test('buildFilterUrl adds, updates and removes filter params', () => {
    assert.equal(
        buildFilterUrl('https://example.test/dashboard/refueling?bike=old&page=2', {
            bike: 'new',
            page: undefined,
            dateFrom: 10,
        }),
        '/dashboard/refueling?bike=new&dateFrom=10'
    );
});

test('buildFilterUrl preserves hash fragments', () => {
    assert.equal(
        buildFilterUrl('https://example.test/dashboard/maintenance#filters', {
            year: 2025,
        }),
        '/dashboard/maintenance?year=2025#filters'
    );
});

test('a year is asked for from its first to its last second', () => {
    assert.deepEqual(periodOfYear('2025'), { year: '2025', dateFrom: startOfDay('2025-01-01'), dateTo: endOfDay('2025-12-31') });
    assert.deepEqual(periodOfYear(''), {});
});

test('two days are asked for as a whole, in any order, and either can be left out', () => {
    const week = { dateFrom: startOfDay('2026-12-24'), dateTo: endOfDay('2026-12-31') };

    assert.deepEqual(periodOfDays('24. 12. 2026', '31. 12. 2026'), week);
    assert.deepEqual(periodOfDays('31. 12. 2026', '24. 12. 2026'), week);
    assert.deepEqual(periodOfDays('24. 12. 2026', ' '), { ...week, dateTo: undefined });
    assert.deepEqual(periodOfDays('', '31. 12. 2026'), { ...week, dateFrom: undefined });
    assert.equal(periodOfDays('24. 12. 2026', 'today'), false);
});
