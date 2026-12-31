const { endOfDay, parseDay, startOfDay } = require('../days');

function parseOptionalInteger(value) {
    if (value === null || value === undefined || value === '') {
        return undefined;
    }

    const parsed = Number.parseInt(value, 10);

    return Number.isFinite(parsed) ? parsed : undefined;
}

function parseFilterState(search = '') {
    const searchParams = new URLSearchParams(search.startsWith('?') ? search.slice(1) : search);
    const year = searchParams.get('year') || undefined;

    return {
        bike: searchParams.get('bike') || '',
        year,
        dateFrom: parseOptionalInteger(searchParams.get('dateFrom')),
        dateTo: parseOptionalInteger(searchParams.get('dateTo')),
    };
}

// What a year comes to in the address.
function periodOfYear(year) {
    return year === '' ? {} : { year, dateFrom: startOfDay(`${year}-01-01`), dateTo: endOfDay(`${year}-12-31`) };
}

// The same for two typed days, of which either can be left out; false when one of them is not a day. The later one can come first.
function periodOfDays(from, to) {
    let [first, last] = [from, to].map((text) => (text.trim() === '' ? undefined : parseDay(text)));
    if (first === null || last === null) {
        return false;
    }
    if (first && last && first > last) {
        [first, last] = [last, first];
    }

    return { dateFrom: first && startOfDay(first), dateTo: last && endOfDay(last) };
}

function buildFilterUrl(currentHref, updates = {}) {
    const url = new URL(currentHref, 'http://localhost');

    Object.entries(updates).forEach(([key, value]) => {
        if (value === undefined || value === null || value === '') {
            url.searchParams.delete(key);
            return;
        }

        url.searchParams.set(key, String(value));
    });

    const search = url.searchParams.toString();

    return `${url.pathname}${search ? `?${search}` : ''}${url.hash}`;
}

module.exports = {
    buildFilterUrl,
    parseFilterState,
    periodOfDays,
    periodOfYear,
};
