// Days are compared, and given to the calendar of the browser, as 2026-12-31. They are typed and shown as 31. 12. 2026,
// the same as App\Form\Type\DayType::FORMAT.

const twoDigits = (number) => String(number).padStart(2, '0');

// Null when it is not a day.
function parseDay(text) {
    const [, day, month, year] = /^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\s*$/.exec(text ?? '') ?? [];
    if (!year) {
        return null;
    }
    const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));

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
