// The other vehicles that are filled at the same pump, after the one the form is about. Each has its own odometer and what
// the pump showed after it. What everybody paid is typed in once, at the end.
const { formatAmount } = require('../common/money');
const { formatNumber, parseNumber } = require('../common/numbers');
const { lowestOdometer, reckon } = require('./figures');

// With the first one. More do not stand around one pump.
const MOST = 4;

function setUpTurns(form, { isLate = false } = {}) {
    const texts = JSON.parse(form.dataset.texts);
    const place = form.querySelector('[data-turns]');
    const template = form.querySelector('[data-turn-template]');
    const button = form.querySelector('[data-add-turn]');
    const firstVehicle = form.querySelector('#refueling_bike');
    const firstReading = form.querySelector('#refueling_fuelQuantity');
    let changed = () => {};
    let added = 0;

    const all = () => [...place.children];
    const part = (turn, name) => turn.querySelector(`[data-part="${name}"]`);
    const typed = (turn, name) => parseNumber(part(turn, name).value);
    const figuresOf = (turn) => JSON.parse(part(turn, 'vehicle').selectedOptions[0].dataset.figures ?? 'null');

    function say(input, message, isTypedIn = true) {
        const row = input.closest('.pump__row');
        const place = row.querySelector('.pump__message');

        input.setCustomValidity(message);
        if (isTypedIn || message === '') {
            row.classList.toggle('pump__row--wrong', message !== '');
            place.textContent = message;
            place.hidden = message === '';
        }
    }

    // A vehicle is filled once.
    function offerVehicles() {
        const selects = [firstVehicle, ...all().map((turn) => part(turn, 'vehicle'))];
        selects.forEach((select) => {
            const taken = selects.filter((other) => other !== select).map(({ value }) => value);
            [...select.options].forEach((option) => {
                option.disabled = option.value !== '' && taken.includes(option.value);
            });
        });
    }

    function showVehicle(turn) {
        const figures = figuresOf(turn);
        const odometer = part(turn, 'odometer');

        turn.toggleAttribute('data-others', figures === null);
        turn.dataset.vehicle = figures?.colour ?? '';
        part(turn, 'name').closest('.pump__row').hidden = figures !== null;
        odometer.required = figures !== null;
        turn.querySelector(`label[for="${odometer.id}"]`).textContent = figures === null ? texts.odometerOptional : texts.odometer;
    }

    // Said only once it is typed in: on the way to 20.05 the pump shows 2.
    function checkReadings(isTypedIn) {
        let before = parseNumber(firstReading.value);
        all().forEach((turn) => {
            const reading = typed(turn, 'reading');
            say(part(turn, 'reading'), before !== null && reading !== null && reading <= before ? texts.notAbove : '', isTypedIn);
            before = reading ?? before;
        });
    }

    function checkOdometers(day) {
        all().forEach((turn) => {
            const figures = figuresOf(turn);
            const odometer = typed(turn, 'odometer');
            const lowest = figures === null ? null : lowestOdometer(figures, day, isLate);
            say(part(turn, 'odometer'), lowest !== null && odometer !== null && odometer < lowest ? texts.tooLow.replace('%minimum%', formatNumber(lowest)) : '');
        });
    }

    // What each one got, next to it. The shares are those after the first vehicle.
    function show(shares, { day, currency }) {
        checkOdometers(day);
        all().forEach((turn, position) => {
            const { litres, paid } = shares[position];
            const figures = figuresOf(turn);
            const { consumption } = figures === null ? { consumption: null } : reckon(figures, {
                day, odometer: typed(turn, 'odometer'), litres, paid, full: part(turn, 'full').checked, previousIsRecorded: true,
            });
            const text = [
                ...(litres === null ? [] : [`${formatNumber(litres, 2)}\u00A0l`]),
                ...(paid === null ? [] : [formatAmount(paid, currency)]),
                ...(consumption === null ? [] : [`${formatNumber(consumption, 2)}\u00A0l/100\u00A0km`]),
            ].join(', ');
            const result = part(turn, 'result');
            if (result.textContent !== text) {
                result.textContent = text;
            }
        });
    }

    function add(known = null) {
        const turn = template.content.firstElementChild.cloneNode(true);
        const vehicle = part(turn, 'vehicle');

        added += 1;
        turn.querySelectorAll('input[data-part]').forEach((input) => {
            const label = input.closest('.pump__row')?.querySelector('label');
            input.id = `pump-turn-${added}-${input.dataset.part}`;
            label?.setAttribute('for', input.id);
        });
        vehicle.prepend(...[...firstVehicle.options].map((option) => option.cloneNode(true)));
        place.append(turn);

        const taken = [firstVehicle, ...all().filter((other) => other !== turn).map((other) => part(other, 'vehicle'))].map(({ value }) => value);
        vehicle.value = known ? known.vehicle ?? '' : [...vehicle.options].find(({ value }) => !taken.includes(value)).value;
        if (vehicle.selectedIndex < 0) {
            // It was deleted since.
            vehicle.value = '';
        }
        if (known) {
            part(turn, 'name').value = known.name;
            part(turn, 'odometer').value = known.odometer ?? '';
            part(turn, 'reading').value = known.reading?.toFixed(2) ?? '';
            part(turn, 'full').checked = known.full;
            turn.dataset.follows = known.follows;
        }

        vehicle.addEventListener('change', update);
        turn.addEventListener('input', () => {
            checkReadings(false);
            changed();
        });
        turn.addEventListener('change', () => {
            checkReadings(true);
            changed();
        });
        part(turn, 'remove').addEventListener('click', () => {
            turn.remove();
            update();
            button.focus();
        });

        return turn;
    }

    function update() {
        all().forEach((turn, position) => {
            showVehicle(turn);
            part(turn, 'number').textContent = texts.nextVehicle.replace('%number%', position + 2);
        });
        button.hidden = all().length + 1 >= MOST;
        offerVehicles();
        checkReadings(true);
        changed();
    }

    button.addEventListener('click', () => {
        const turn = add();
        update();
        part(turn, figuresOf(turn) === null ? 'reading' : 'odometer').focus();
    });
    firstVehicle.addEventListener('change', update);
    firstReading.addEventListener('change', () => checkReadings(true));

    return {
        isJoint: () => all().length > 0,
        // Called with every change, to work out everything again.
        onChange: (listener) => { changed = listener; },
        readings: () => all().map((turn) => typed(turn, 'reading')),
        show,
        fill: (turns) => {
            turns.forEach(add);
            update();
        },
        read: () => all().map((turn) => ({
            vehicle: part(turn, 'vehicle').value || null,
            name: part(turn, 'vehicle').value ? '' : part(turn, 'name').value.trim(),
            odometer: typed(turn, 'odometer'),
            reading: typed(turn, 'reading'),
            full: part(turn, 'full').checked,
            follows: turn.dataset.follows !== 'false',
        })),
        // Where a message about a field of one of them belongs.
        fieldOf: (position, name) => all()[position]?.querySelector(`[data-part="${name}"]`) ?? null,
    };
}

module.exports = { setUpTurns };
