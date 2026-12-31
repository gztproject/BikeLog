const { parseNumber } = require('../common/numbers');

// What the service comes to. A cost that is empty, or not a number yet, counts as nothing.
function totalCost(costs) {
    return costs.reduce((sum, cost) => sum + (parseNumber(cost) ?? 0), 0);
}

// The place of a new task in the form: after the highest one in use, which need not be how many there are.
function nextPlace(names) {
    const places = names.map((name) => Number(/\[(\d+)\]\[task\]$/.exec(name)?.[1] ?? -1));

    return Math.max(-1, ...places) + 1;
}

module.exports = { nextPlace, totalCost };
