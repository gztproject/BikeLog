// A day can be typed, or picked from the calendar of the browser or the phone (templates/form/_calendar.html.twig).
const { formatDay, parseDay } = require('./days');

function setUpDayField(picker) {
    const calendar = picker.querySelector('input');
    const field = picker.parentElement.querySelector('input');
    const follow = () => {
        calendar.value = parseDay(field.value) ?? '';
    };

    field.addEventListener('input', follow);
    field.addEventListener('change', follow);
    calendar.addEventListener('click', () => {
        // A phone opens it by itself; with a mouse it would only open from the small icon of the browser.
        try {
            calendar.showPicker();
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
