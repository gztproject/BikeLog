import 'eonasdan-bootstrap-datetimepicker';
import moment from 'moment';

const { createDateTimePickerOptions, DATE_FORMAT } = require('../common/dateTimePickerOptions');
const { setUpForm } = require('./form');

// Where the refuelling takes place, as the browser tells it.
function setUpPlace(form) {
    const [latitude, longitude] = ['latitude', 'longitude'].map((name) => form.querySelector(`#refueling_${name}`));
    const status = form.querySelector('#refueling-location-status');
    const summary = form.querySelector('[data-place]');
    const texts = JSON.parse(form.dataset.texts);

    function show(state) {
        status.classList.remove('status-pending', 'status-ready', 'status-error', 'status-unsupported');
        status.classList.add(`status-${state}`);
        status.textContent = status.dataset[`${state}Label`];
        summary.textContent = state === 'ready' ? `, ${texts.place}` : '';
    }

    function locate() {
        if (!window.navigator.geolocation) {
            show('unsupported');
            return;
        }

        show('pending');
        window.navigator.geolocation.getCurrentPosition(({ coords }) => {
            latitude.value = coords.latitude;
            longitude.value = coords.longitude;
            show('ready');
        }, () => {
            latitude.value = '';
            longitude.value = '';
            show('error');
        }, {
            enableHighAccuracy: true,
            timeout: 10000,
            maximumAge: 300000,
        });
    }

    form.querySelector('#refresh-location').addEventListener('click', locate);
    locate();
}

$(function () {
    const form = document.querySelector('.pump');
    const $date = $('#datetimepicker1');

    $date.datetimepicker(createDateTimePickerOptions({ format: DATE_FORMAT }));
    // Today where the rider is, which near midnight is not always today where the server is.
    // A form that came back to be corrected keeps the day that was entered.
    if (form.hasAttribute('data-fresh')) {
        $date.data('DateTimePicker').date(moment());
    }

    setUpForm(form);
    setUpPlace(form);
});
