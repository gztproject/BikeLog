// Narrows a list to a year, at once, or to the days between two dates, when both are filled in.
const { dayOf, formatDay, parseDay } = require('../days');
const { buildFilterUrl, parseFilterState, periodOfDays, periodOfYear } = require('./dateBikeFilterState');

const form = document.querySelector('.filter-panel__fields');
const [year, from, to] = ['Year', 'From', 'To'].map((name) => form.querySelector(`#dateField${name}`));

function show(period) {
    window.location.assign(buildFilterUrl(window.location.href, {
        year: undefined,
        dateFrom: undefined,
        dateTo: undefined,
        page: undefined,
        ...period,
    }));
}

function fillIn(field, seconds) {
    field.value = seconds === undefined ? '' : formatDay(dayOf(new Date(seconds * 1000)));
    field.dispatchEvent(new Event('change', { bubbles: true }));
}

const { dateFrom, dateTo } = parseFilterState(window.location.search);
fillIn(from, dateFrom);
fillIn(to, dateTo);

[from, to].forEach((field) => field.addEventListener('change', () => {
    field.setCustomValidity(field.value.trim() === '' || parseDay(field.value) ? '' : form.dataset.invalid);
}));
year.addEventListener('change', () => show(periodOfYear(year.value)));
form.addEventListener('submit', (event) => {
    event.preventDefault();
    const period = periodOfDays(from.value, to.value);
    if (period) {
        show(period);
    }
});
form.querySelector('#clearFilterBtn').addEventListener('click', () => show({}));
