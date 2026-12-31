const defaultIcons = {
    time: 'fa fa-clock',
    date: 'fa fa-calendar',
    up: 'fa fa-arrow-up',
    down: 'fa fa-arrow-down',
    previous: 'fa fa-arrow-left',
    next: 'fa fa-arrow-right',
    today: 'fa fa-calendar-day',
    clear: 'fa fa-backspace',
    close: 'fa fa-times',
};

// How a date is typed in and shown: 31. 12. 2026. The forms read the same format (DateTimePickerType::FORMAT).
const DATE_FORMAT = 'D. M. YYYY';

function createDateTimePickerOptions(options = {}) {
    const { icons, ...rest } = options;

    return {
        locale: 'sl',
        icons: { ...defaultIcons, ...icons },
        ...rest,
    };
}

module.exports = {
    createDateTimePickerOptions,
    DATE_FORMAT,
    defaultIcons,
};
