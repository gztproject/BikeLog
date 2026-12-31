import '../common/datePicker';

$(function () {
    $('#bike_vin').on('input', function onVinInput() {
        this.value = this.value.toUpperCase().replace(/\s+/g, '');
    });

    // The form takes the colour that is chosen, so one sees how it looks.
    $('input[name="bike[colour]"]').on('change', function onColourChosen() {
        this.form.dataset.vehicle = this.value;
    });
});
