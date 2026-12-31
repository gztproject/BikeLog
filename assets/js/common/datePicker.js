import 'eonasdan-bootstrap-datetimepicker';

const { createDateTimePickerOptions, DATE_FORMAT } = require('./dateTimePickerOptions');

// Any date field marked js-date-picker gets the app's calendar.
$(function () {
    $('.js-date-picker').each(function attachCalendar() {
        $(this).datetimepicker(
            createDateTimePickerOptions({
                format: DATE_FORMAT,
                // An optional date stays empty until one is picked.
                useCurrent: false,
            })
        );
    });
});
