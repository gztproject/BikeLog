// A day can be typed, or picked from the calendar of the browser or the phone (templates/form/_calendar.html.twig).
const { formatDay, parseDay } = require('./days');

function setUpDayField(picker) {
    const calendar = picker.querySelector('input');
    const field = picker.parentElement.querySelector('input');
    const follow = () => {
        calendar.value = parseDay(field.value) ?? '';
    };

    field.addEventListener('input', follow);
    field.addEventListener('change', () => {
        follow();
        // 01.05.26 is shown as it was understood.
        if (calendar.value !== '') {
            field.value = formatDay(calendar.value);
        }
    });
    calendar.addEventListener('click', (event) => {
        // A phone opens it by itself; with a mouse it would only open from the small icon of the browser.
        try {
            calendar.showPicker();
            // Firefox opens it on this click as well, and opened twice it is closed again.
            event.preventDefault();
        } catch (error) {
            // Then the day is typed.
        }
    });
    calendar.addEventListener('change', () => {
        field.value = calendar.value === '' ? '' : formatDay(calendar.value);
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.dispatchEvent(new Event('change', { bubbles: true }));
    });

    follow();
    picker.hidden = false;
}

module.exports = { setUpDayField };
