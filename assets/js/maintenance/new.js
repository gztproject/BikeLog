import '../common/datePicker';

const { setUpForm } = require('./form');

$(function () {
    setUpForm(document.querySelector('form[name="maintenance"]'));
});
