// The form of a refuelling, new or corrected: shows what the tank comes to while it is typed in.
const { dayOf, parseDay } = require('../common/days');
const { currencySign, formatAmount, formatPerLitre, isEuro } = require('../common/money');
const { formatNumber, parseNumber } = require('../common/numbers');
const { lowestOdometer, ownShare, reckon, shares, startOfTrip } = require('./figures');

// With turns (./turns.js) other vehicles can be filled at the same pump.
function setUpForm(form, { isLate = false, turns = null } = {}) {
    const texts = JSON.parse(form.dataset.texts);
    const find = (selector) => form.querySelector(selector);
    const [vehicleField, dateField, odometer, litres, paid, full, previousIsRecorded] = [
        'bike', 'datetime', 'odometer', 'fuelQuantity', 'price', 'isTankFull', 'isNotBreakingContinuum',
    ].map((name) => find(`#refueling_${name}`));
    const since = find('[data-since]');
    const sinceField = find('#refueling-relative-mileage');
    const odometerMessage = find('#refueling-odometer-feedback');
    const somebodyBefore = find('#refueling-somebody-before');
    const pumpStart = find('#refueling_pumpStart');
    const startMessage = find('#refueling-start-feedback');
    const currency = find('#refueling_currency');
    const euros = find('#refueling_euros');
    const rates = JSON.parse(form.dataset.rates);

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

    const isJoint = () => turns?.isJoint() ?? false;

    const amount = () => parseNumber(paid.value);
    const before = () => (somebodyBefore?.checked ? parseNumber(pumpStart.value) : 0);

    // What went into the vehicle: all that the pump shows, or what it shows less what it began with.
    function share() {
        const shown = { litres: parseNumber(litres.value), paid: amount() };

        return before() === 0 ? shown : ownShare({ before: before(), ...shown });
    }

    // With others at the pump each of them has its own result, and only the price per litre is the same for all.
    function showJointResult() {
        const readings = turns.readings();
        const all = shares({ readings: before() === 0 ? readings : [before(), ...readings], paid: amount() });
        const total = readings.at(-1);

        turns.show(before() === 0 ? all : all.slice(1), currency.value);
        write('[data-per-litre]', total > 0 && amount() !== null ? formatPerLitre(amount() / total, currency.value) : '–');
    }

    function showShare(share) {
        if (!somebodyBefore) {
            return;
        }
        const known = somebodyBefore.checked && share.litres !== null;
        const text = (share.paid === null ? texts.shareLitres : texts.share)
            .replace('%whose%', texts.yourShare);

        find('[data-share]').hidden = !known;
        write('[data-share]', known
            ? text.replace('%litres%', formatNumber(share.litres, 2)).replace('%paid%', formatAmount(share.paid ?? 0, currency.value))
            : '');
    }

    function showResult() {
        if (isJoint()) {
            showJointResult();
            return;
        }
        const figures = vehicle();
        const own = share();
        const { consumption, pricePerLitre, verdict } = reckon(figures, {
            day: day(),
            odometer: parseNumber(odometer.value),
            litres: own.litres,
            paid: own.paid,
            full: full.checked,
            previousIsRecorded: previousIsRecorded.checked,
        });

        showShare(own);
        write('[data-consumption]', consumption === null ? '–' : formatNumber(consumption, 2));
        write('[data-per-litre]', pricePerLitre === null ? '–' : formatPerLitre(pricePerLitre, currency.value));
        write('[data-verdict]', verdict === null ? '' : texts[verdict].replace('%average%', formatNumber(figures.average ?? 0, 2)));
    }

    function checkOdometer() {
        const lowest = lowestOdometer(vehicle(), day(), isLate);
        const typed = parseNumber(odometer.value);
        const message = lowest !== null && typed !== null && typed < lowest
            ? texts.tooLow.replace('%minimum%', formatNumber(lowest))
            : '';

        odometer.setCustomValidity(message);
        odometer.closest('.pump__row').classList.toggle('pump__row--wrong', message !== '');
        odometerMessage.textContent = message;
        odometerMessage.hidden = message === '';
    }

    // Said only once the figures are typed in: on the way to 20.05 the pump shows 2.
    function checkStart(isTypedIn) {
        if (!somebodyBefore) {
            return;
        }
        // With others at the pump the first of them says it (./turns.js).
        const total = isJoint() ? null : parseNumber(litres.value);
        const message = before() !== null && total !== null && ownShare({ before: before(), litres: total, paid: null }).litres === null && somebodyBefore.checked
            ? texts.startTooHigh
            : '';

        pumpStart.setCustomValidity(message);
        if (isTypedIn || message === '') {
            pumpStart.closest('.pump__row').classList.toggle('pump__row--wrong', message !== '');
            startMessage.textContent = message;
            startMessage.hidden = message === '';
        }
    }

    function showSomebodyBefore() {
        if (!somebodyBefore) {
            return;
        }
        const isShared = somebodyBefore.checked;

        pumpStart.closest('.pump__row').hidden = !isShared;
        // Left out when nobody was, but still there when the box is ticked again: the pump does not show it twice.
        pumpStart.disabled = !isShared;
        pumpStart.required = isShared;
        showLabels();
    }

    // With others at the pump the figures are for everybody together.
    function showLabels() {
        const isShared = somebodyBefore?.checked ?? false;
        const label = (name) => form.querySelector(`label[for="refueling_${name}"]`);

        label('fuelQuantity').textContent = isShared ? texts.fuelTotal : texts.fuel;
        label('price').textContent = isJoint() || isShared ? texts.paidTotal : texts.paid;
    }

    // What another currency comes to is entered later as well, so the field only offers it. The last rate is a hint.
    function showCurrency() {
        const isForeign = !isEuro(currency.value);
        const rate = rates[currency.value]?.rate;

        write('[data-unit]', currencySign(currency.value));
        euros.closest('.pump__row').hidden = !isForeign;
        euros.disabled = !isForeign;
        euros.placeholder = rate && amount() ? `≈ ${formatNumber(amount() * rate, 2)}` : texts.eurosLater;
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
        const shown = isJoint() ? turns.vehicles() : [vehicleField.value];
        form.querySelectorAll('[data-latest]').forEach((list) => {
            list.hidden = !shown.includes(list.dataset.latest);
        });
    }

    function showDay() {
        const isToday = day() === dayOf(new Date());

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
    currency.addEventListener('change', () => {
        showCurrency();
        showResult();
    });
    paid.addEventListener('input', showCurrency);
    if (somebodyBefore) {
        somebodyBefore.addEventListener('change', () => {
            showSomebodyBefore();
            checkStart(true);
            showResult();
            if (somebodyBefore.checked) {
                pumpStart.focus();
            }
        });
        pumpStart.addEventListener('input', showResult);
        [pumpStart, litres].forEach((field) => {
            field.addEventListener('input', () => checkStart(false));
            field.addEventListener('change', () => checkStart(true));
        });
    }
    [full, previousIsRecorded].forEach((field) => field.addEventListener('change', refresh));
    dateField.addEventListener('change', refresh);

    // A field that has to be corrected must not stay folded away.
    form.addEventListener('invalid', (event) => {
        event.target.closest('details')?.setAttribute('open', '');
    }, true);

    turns?.onChange(() => {
        showVehicle();
        showLabels();
        checkStart(true);
        refresh();
    });
    showSomebodyBefore();
    showCurrency();
    refresh();
}

module.exports = { setUpForm };
