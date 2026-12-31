import 'eonasdan-bootstrap-datetimepicker';
import moment from 'moment';

const { createDateTimePickerOptions, DATE_FORMAT } = require('../common/dateTimePickerOptions');

$(function () {
    $('#bike_purchaseDate').datetimepicker(
        createDateTimePickerOptions({
            format: DATE_FORMAT,
        })
    );

    $('#bike_vin').on('input', function onVinInput() {
        this.value = this.value.toUpperCase().replace(/\s+/g, '');
    });
});
