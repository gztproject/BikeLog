const test = require('node:test');
const assert = require('node:assert/strict');

const { nextPlace, totalCost } = require('../../../assets/js/maintenance/checklist');

test('the total adds up what is typed in, with a comma as well as with a point', () => {
    assert.equal(totalCost(['10.50', '5', '2,25']), 17.75);
    assert.equal(totalCost(['14,50', '62,25', '0,25']), 77);
});

test('a cost that is empty or not a number yet counts as nothing', () => {
    assert.equal(totalCost([]), 0);
    assert.equal(totalCost(['', 'abc', '-4', '12.']), 12);
});

test('a new task comes after the highest place in use, not after how many there are', () => {
    const name = (place) => `maintenance[maintenanceTaskCommands][${place}][task]`;

    assert.equal(nextPlace([]), 0);
    assert.equal(nextPlace([name(0), name(1)]), 2);
    assert.equal(nextPlace([name(7), name(2)]), 8, 'one in between was removed');
});
