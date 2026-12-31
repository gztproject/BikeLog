// The form of a refuelling, new or corrected: shows what the tank comes to while it is typed in.
const { formatEurosPerLitre } = require('../common/money');
const { formatNumber, parseNumber } = require('../common/numbers');
const { lowestOdometer, parseDay, reckon, startOfTrip } = require('./figures');

function setUpForm(form) {
    const texts = JSON.parse(form.dataset.texts);
    const find = (selector) => form.querySelector(selector);
    const [vehicleField, dateField, odometer, litres, paid, full, previousIsRecorded] = [
        'bike', 'datetime', 'odometer', 'fuelQuantity', 'price', 'isTankFull', 'isNotBreakingContinuum',
    ].map((name) => find(`#refueling_${name}`));
    const since = find('[data-since]');
    const sinceField = find('#refueling-relative-mileage');
    const odometerMessage = find('#refueling-odometer-feedback');

    const vehicle = () => JSON.parse((vehicleField ? vehicleField.selectedOptions[0] : form).dataset.figures);
    const day = () => parseDay(dateField.value);
    const start = () => startOfTrip(vehicle(), day(), previousIsRecorded.checked);

    // Says it only when it changes, so that a screen reader does not repeat itself.
    const write = (selector, text) => {
        const place = find(selector);
        if (place.textContent !== text) {
            place.textContent = text;
        }
    };

    function showResult() {
        const figures = vehicle();
        const { consumption, pricePerLitre, verdict } = reckon(figures, {
            day: day(),
            odometer: parseNumber(odometer.value),
            litres: parseNumber(litres.value),
            paid: parseNumber(paid.value),
            full: full.checked,
            previousIsRecorded: previousIsRecorded.checked,
        });

        write('[data-consumption]', consumption === null ? '–' : formatNumber(consumption, 2));
        write('[data-per-litre]', pricePerLitre === null ? '–' : formatEurosPerLitre(pricePerLitre));
        write('[data-verdict]', verdict === null ? '' : texts[verdict].replace('%average%', formatNumber(figures.average ?? 0, 2)));
    }

    function checkOdometer() {
        const lowest = lowestOdometer(vehicle(), day());
        const typed = parseNumber(odometer.value);
        const message = lowest !== null && typed !== null && typed < lowest
            ? texts.tooLow.replace('%minimum%', formatNumber(lowest))
            : '';

        odometer.setCustomValidity(message);
        odometer.closest('.pump__row').classList.toggle('pump__row--wrong', message !== '');
        odometerMessage.textContent = message;
        odometerMessage.hidden = message === '';
    }

    function showTrip() {
        if (!since) {
            return;
        }
        const from = start();
        since.hidden = from === null;
        since.querySelector('label').textContent = vehicle().previous ? texts.sinceRefuelling : texts.sincePurchase;

        const typed = parseNumber(odometer.value);
        sinceField.value = from !== null && typed !== null && typed >= from ? typed - from : '';
    }

    function showVehicle() {
        form.dataset.vehicle = vehicle().colour;
        form.querySelectorAll('[data-latest]').forEach((list) => {
            list.hidden = list.dataset.latest !== vehicleField.value;
        });
    }

    function showDay() {
        const now = new Date();
        const isToday = dateField.value.replace(/\s/g, '') === `${now.getDate()}.${now.getMonth() + 1}.${now.getFullYear()}`;

        write('[data-when]', isToday ? `${texts.today}, ${dateField.value}` : dateField.value);
    }

    function refresh() {
        showDay();
        showTrip();
        checkOdometer();
        showResult();
    }

    if (vehicleField) {
        vehicleField.addEventListener('change', () => {
            showVehicle();
            refresh();
        });
    }
    if (sinceField) {
        sinceField.addEventListener('input', () => {
            const from = start();
            const typed = parseNumber(sinceField.value);
            odometer.value = from === null || typed === null ? '' : from + Math.trunc(typed);
            checkOdometer();
            showResult();
        });
    }
    odometer.addEventListener('input', refresh);
    [litres, paid].forEach((field) => field.addEventListener('input', showResult));
    [full, previousIsRecorded].forEach((field) => field.addEventListener('change', refresh));
    dateField.addEventListener('change', refresh);
    // The calendar says so in its own way when a day is picked.
    $(dateField).closest('.date').add(dateField).on('dp.change', refresh);

    // A field that has to be corrected must not stay folded away.
    form.addEventListener('invalid', (event) => {
        event.target.closest('details')?.setAttribute('open', '');
    }, true);

    refresh();
}

module.exports = { setUpForm };
