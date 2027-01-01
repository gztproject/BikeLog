const test = require('node:test');
const assert = require('node:assert/strict');

const { setUpDayField } = require('../../../assets/js/common/dayField');

function dayField({ value = '', showPicker = () => {} } = {}) {
    const field = Object.assign(new EventTarget(), { value });
    const calendar = Object.assign(new EventTarget(), { value: '', showPicker });
    setUpDayField({ querySelector: () => calendar, parentElement: { querySelector: () => field }, hidden: true });

    return { field, calendar };
}

function click(calendar) {
    const event = new Event('click', { cancelable: true });
    calendar.dispatchEvent(event);

    return event;
}

test('the calendar is opened once: by the page, or by the browser where the page cannot', () => {
    let opened = 0;
    const shown = click(dayField({ showPicker: () => { opened += 1; } }).calendar);
    assert.deepEqual([opened, shown.defaultPrevented], [1, true], 'Firefox would open it a second time, which closes it');

    const left = click(dayField({ showPicker: () => { throw new Error('not here'); } }).calendar);
    assert.equal(left.defaultPrevented, false);
});

test('the calendar shows the day that was typed, and the field the way it was understood', () => {
    const { field, calendar } = dayField({ value: '1. 5. 2026' });
    assert.equal(calendar.value, '2026-05-01');

    field.value = '02.06.26';
    field.dispatchEvent(new Event('input'));
    assert.deepEqual([calendar.value, field.value], ['2026-06-02', '02.06.26'], 'it does not change under the fingers');
    field.dispatchEvent(new Event('change'));
    assert.equal(field.value, '2. 6. 2026');

    field.value = '31. 2. 2026';
    field.dispatchEvent(new Event('change'));
    assert.deepEqual([calendar.value, field.value], ['', '31. 2. 2026'], 'what is not a day is left as it was typed');
});

test('a day picked from the calendar is written the way the pages do', () => {
    const { field, calendar } = dayField();
    calendar.value = '2026-12-31';
    calendar.dispatchEvent(new Event('change'));
    assert.equal(field.value, '31. 12. 2026');
});
