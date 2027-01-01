// Days are compared, and given to the calendar of the browser, as 2026-12-31. They are typed and shown as 31. 12. 2026,
// and read the same way as in App\Form\DataTransformer\DayTransformer.

const twoDigits = (number) => String(number).padStart(2, '0');

// 1. 5. 35 is 2035. What would be further than this many years ahead is in the past century.
const YEARS_AHEAD = 10;

// Null when it is not a day.
function parseDay(text) {
    const [, day, month, written] = /^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4}|\d{2})\.?\s*$/.exec(text ?? '') ?? [];
    if (!written) {
        return null;
    }
    let year = Number(written);
    if (written.length === 2) {
        year += 2000;
        year -= year > new Date().getFullYear() + YEARS_AHEAD ? 100 : 0;
    }
    const date = new Date(Date.UTC(year, Number(month) - 1, Number(day)));

    return date.getUTCMonth() === Number(month) - 1 ? date.toISOString().slice(0, 10) : null;
}

function formatDay(day) {
    return day.split('-').reverse().map(Number).join('. ');
}

// The day it is on the clock of the browser.
function dayOf(date) {
    return `${date.getFullYear()}-${twoDigits(date.getMonth() + 1)}-${twoDigits(date.getDate())}`;
}

// The first and the last second of a day on the clock of the browser, as seconds since 1970.
function startOfDay(day) {
    return new Date(`${day}T00:00:00`).getTime() / 1000;
}

function endOfDay(day) {
    return new Date(`${day}T23:59:59`).getTime() / 1000;
}

module.exports = { dayOf, endOfDay, formatDay, parseDay, startOfDay };
