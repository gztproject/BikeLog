document.querySelector('#bike_vin').addEventListener('input', ({ target }) => {
    target.value = target.value.toUpperCase().replace(/\s+/g, '');
});

// The form takes the colour that is chosen, so one sees how it looks.
document.querySelectorAll('input[name="bike[colour]"]').forEach((choice) => {
    choice.addEventListener('change', () => {
        choice.form.dataset.vehicle = choice.value;
    });
});
