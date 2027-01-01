// Several vehicles that are filled at the same pump, one after another. Each has the same fields under its own name: its
// odometer, the distance, and what the pump showed after it. What everybody paid is typed in once, at the end. With one
// vehicle there are the fields of the form itself (data-alone), and its figures move along when another one is added.
// The form begins with those who were there the last time, so one that nothing is typed in for is left out.
const { parseDay } = require('../common/days');
const { formatAmount } = require('../common/money');
const { formatNumber, parseNumber } = require('../common/numbers');
const { lowestOdometer, reckon, startOfTrip } = require('./figures');

// More do not stand around one pump.
const MOST = 4;

// One that was entered before (isLate) is corrected whole: leaving a vehicle out is then only possible by removing it.
function setUpTurns(form, { isLate = false } = {}) {
    const texts = JSON.parse(form.dataset.texts);
    const place = form.querySelector('[data-turns]');
    const template = form.querySelector('[data-turn-template]');
    const previousPlace = form.querySelector('[data-previous]');
    const previousTemplate = form.querySelector('[data-previous-template]');
    const button = form.querySelector('[data-add-turn]');
    const somebodyBefore = form.querySelector('#refueling-somebody-before');
    const pumpStart = form.querySelector('#refueling_pumpStart');
    const dateField = form.querySelector('#refueling_datetime');
    const alone = Object.fromEntries(Object.entries({
        vehicle: 'bike', odometer: 'odometer', reading: 'fuelQuantity', full: 'isTankFull', follows: 'isNotBreakingContinuum',
    }).map(([name, id]) => [name, form.querySelector(`#refueling_${id}`)]));
    // Whether the refuelling before is recorded is asked further down, where it is for one vehicle.
    const previousOf = new WeakMap();
    let changed = () => {};
    let added = 0;

    const all = () => [...place.children];
    const isJoint = () => all().length > 0;
    const day = () => parseDay(dateField.value);
    const part = (turn, name) => turn.querySelector(`[data-part="${name}"]`);
    const follows = (turn) => previousOf.get(turn).querySelector('input');
    const typed = (turn, name) => parseNumber(part(turn, name).value);
    // Asked each time: what is still on the phone is added to them when it is known (./new.js).
    const figuresOf = (turn) => {
        const vehicle = part(turn, 'vehicle').value;

        return vehicle === '' ? null : JSON.parse([...alone.vehicle.options].find(({ value }) => value === vehicle).dataset.figures);
    };
    const hasFigures = (turn) => ['odometer', 'reading'].some((name) => part(turn, name).value.trim() !== '');

    // Those that are saved. One of them is the rider's own, and is asked for when there is none yet.
    function those() {
        const filledIn = all().filter((turn) => isLate || hasFigures(turn));
        const own = [...filledIn, ...all()].find((turn) => figuresOf(turn) !== null);

        return all().filter((turn) => filledIn.includes(turn) || turn === own);
    }

    function write(output, text) {
        if (output.textContent !== text) {
            output.textContent = text;
        }
    }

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

    // A vehicle is filled once, and one of them is the rider's own.
    function offerVehicles() {
        const own = all().filter((turn) => figuresOf(turn) !== null);
        all().forEach((turn) => {
            const taken = all().filter((other) => other !== turn).map((other) => part(other, 'vehicle').value);
            const isOnlyOwn = own.length === 1 && own[0] === turn;
            [...part(turn, 'vehicle').options].forEach((option) => {
                option.disabled = option.value === '' ? isOnlyOwn : taken.includes(option.value);
            });
            part(turn, 'remove').disabled = isOnlyOwn;
        });
    }

    function showVehicle(turn) {
        const figures = figuresOf(turn);
        const odometer = part(turn, 'odometer');

        turn.toggleAttribute('data-others', figures === null);
        turn.dataset.vehicle = figures?.colour ?? '';
        part(turn, 'name').closest('.pump__row').hidden = figures !== null;
        turn.querySelector(`label[for="${odometer.id}"]`).textContent = figures === null ? texts.odometerOptional : texts.odometer;
        previousOf.get(turn).hidden = figures === null;
        previousOf.get(turn).querySelector('span').textContent = part(turn, 'vehicle').selectedOptions[0].text;
    }

    const startOf = (turn) => {
        const figures = figuresOf(turn);

        return figures === null ? null : startOfTrip(figures, day(), follows(turn).checked);
    };

    // What a trip meter shows. It is not saved: it fills in the odometer, and the other way round.
    function showTrip(turn) {
        const since = part(turn, 'since');
        const from = startOf(turn);
        const odometer = typed(turn, 'odometer');

        since.closest('.pump__row').hidden = from === null;
        turn.querySelector(`label[for="${since.id}"]`).textContent = figuresOf(turn)?.previous ? texts.sinceRefuelling : texts.sincePurchase;
        if (since !== document.activeElement) {
            since.value = from !== null && odometer !== null && odometer >= from ? odometer - from : '';
        }
    }

    // Said only once it is typed in: on the way to 20.05 the pump shows 2.
    function checkReadings(isTypedIn) {
        let before = somebodyBefore.checked ? parseNumber(pumpStart.value) : null;
        all().forEach((turn) => {
            const reading = typed(turn, 'reading');
            say(part(turn, 'reading'), before !== null && reading !== null && reading <= before ? texts.notAbove : '', isTypedIn);
            before = reading ?? before;
        });
    }

    function checkOdometer(turn) {
        const figures = figuresOf(turn);
        const odometer = typed(turn, 'odometer');
        const lowest = figures === null ? null : lowestOdometer(figures, day(), isLate);

        say(part(turn, 'odometer'), lowest !== null && odometer !== null && odometer < lowest ? texts.tooLow.replace('%minimum%', formatNumber(lowest)) : '');
    }

    // What each one got, below its figures.
    function show(shares, currency) {
        const saved = those();
        all().forEach((turn) => {
            const isSaved = saved.includes(turn);
            const { litres, paid } = isSaved ? shares[saved.indexOf(turn)] : { litres: null, paid: null };
            const figures = figuresOf(turn);
            const { consumption, verdict } = figures === null || litres === null ? { consumption: null, verdict: null } : reckon(figures, {
                day: day(), odometer: typed(turn, 'odometer'), litres, paid, full: part(turn, 'full').checked, previousIsRecorded: follows(turn).checked,
            });

            part(turn, 'reading').required = isSaved;
            part(turn, 'odometer').required = isSaved && figures !== null;
            showTrip(turn);
            checkOdometer(turn);
            write(part(turn, 'result'), [
                ...(litres === null ? [] : [`${formatNumber(litres, 2)}\u00A0l`]),
                ...(paid === null ? [] : [formatAmount(paid, currency)]),
                ...(consumption === null && verdict === null ? [] : [`${consumption === null ? '–' : formatNumber(consumption, 2)}\u00A0l/100\u00A0km`]),
            ].join(', '));
            write(part(turn, 'verdict'), !isSaved ? texts.leftOut : verdict === null ? '' : texts[verdict].replace('%average%', formatNumber(figures.average ?? 0, 2)));
        });
    }

    // The fields for one vehicle are out of the way while there are several: a field that is not seen must not be asked for.
    function showWhichFields() {
        form.toggleAttribute('data-joint', isJoint());
        form.querySelectorAll('[data-alone]').forEach((element) => {
            [element, ...element.querySelectorAll('input, select')].forEach((field) => { field.disabled = isJoint(); });
        });
    }

    function add(known = null) {
        const turn = template.content.firstElementChild.cloneNode(true);
        const previous = previousTemplate.content.firstElementChild.cloneNode(true);
        const vehicle = part(turn, 'vehicle');

        added += 1;
        turn.querySelectorAll('input[data-part]').forEach((input) => {
            const label = input.closest('.pump__row')?.querySelector('label');
            input.id = `pump-turn-${added}-${input.dataset.part}`;
            label?.setAttribute('for', input.id);
        });
        vehicle.prepend(...[...alone.vehicle.options].map((option) => option.cloneNode(true)));
        previousOf.set(turn, previous);
        place.append(turn);

        const taken = all().filter((other) => other !== turn).map((other) => part(other, 'vehicle').value);
        // Somebody else's, which comes last, can be there more than once.
        vehicle.value = known ? known.vehicle ?? '' : [...vehicle.options].find(({ value }) => value === '' || !taken.includes(value)).value;
        if (vehicle.selectedIndex < 0) {
            // It was deleted since.
            vehicle.value = '';
        }
        if (known) {
            part(turn, 'name').value = known.name;
            part(turn, 'odometer').value = known.odometer ?? '';
            part(turn, 'reading').value = known.reading?.toFixed(2) ?? '';
            part(turn, 'full').checked = known.full;
            follows(turn).checked = known.follows;
        }

        vehicle.addEventListener('change', update);
        part(turn, 'since').addEventListener('input', ({ target }) => {
            const from = startOf(turn);
            const distance = parseNumber(target.value);
            part(turn, 'odometer').value = from === null || distance === null ? '' : from + Math.trunc(distance);
        });
        turn.addEventListener('input', () => {
            checkReadings(false);
            changed();
        });
        turn.addEventListener('change', () => {
            checkReadings(true);
            changed();
        });
        previous.addEventListener('change', () => changed());
        part(turn, 'up').addEventListener('click', () => move(turn.previousElementSibling, turn, 'up'));
        part(turn, 'down').addEventListener('click', () => move(turn, turn.nextElementSibling, 'down'));
        part(turn, 'remove').addEventListener('click', () => {
            turn.remove();
            if (all().length === 1) {
                leaveOne();
            }
            update();
            button.focus();
        });

        return turn;
    }

    // The two change places. What the pump showed stays where it is: it goes on counting, whoever is next. Only past one
    // that is left out it goes along.
    function move(first, second, way) {
        const [firstReading, secondReading] = [first, second].map((turn) => part(turn, 'reading').closest('.pump__row'));
        const areBothFilledIn = hasFigures(first) && hasFigures(second);

        first.before(second);
        if (areBothFilledIn) {
            firstReading.after(secondReading);
            part(second, 'full').closest('.pump__row').before(firstReading);
        }
        update();

        // The button that was touched is somewhere else now, and at either end there is only the other one.
        const moved = way === 'up' ? second : first;
        const touched = part(moved, way);
        (touched.disabled ? part(moved, way === 'up' ? 'down' : 'up') : touched).focus();
    }

    const read = () => those().map((turn) => ({
        vehicle: part(turn, 'vehicle').value || null,
        name: part(turn, 'vehicle').value ? '' : part(turn, 'name').value.trim(),
        odometer: typed(turn, 'odometer'),
        reading: typed(turn, 'reading'),
        full: part(turn, 'full').checked,
        follows: follows(turn).checked,
    }));

    function leaveOne() {
        const [turn] = all();

        alone.vehicle.value = part(turn, 'vehicle').value || alone.vehicle.value;
        ['odometer', 'reading'].forEach((name) => { alone[name].value = part(turn, name).value; });
        alone.full.checked = part(turn, 'full').checked;
        alone.follows.checked = follows(turn).checked;
        turn.remove();
    }

    function update() {
        all().forEach((turn, position) => {
            showVehicle(turn);
            part(turn, 'number').textContent = texts.nextVehicle.replace('%number%', position + 1);
            part(turn, 'place').textContent = `${position + 1}.`;
            part(turn, 'up').disabled = position === 0;
            part(turn, 'down').disabled = position === all().length - 1;
        });
        previousPlace.replaceChildren(...all().map((turn) => previousOf.get(turn)));
        // The form has the colour of the first one.
        const own = all().find((turn) => figuresOf(turn) !== null);
        if (own) {
            alone.vehicle.value = part(own, 'vehicle').value;
        }
        button.hidden = all().length >= MOST;
        showWhichFields();
        offerVehicles();
        checkReadings(true);
        changed();
    }

    button.addEventListener('click', () => {
        if (!isJoint()) {
            add({
                vehicle: alone.vehicle.value,
                name: '',
                odometer: parseNumber(alone.odometer.value),
                reading: parseNumber(alone.reading.value),
                full: alone.full.checked,
                follows: alone.follows.checked,
            });
        }
        const turn = add();
        update();
        part(turn, figuresOf(turn) === null ? 'reading' : 'odometer').focus();
    });
    [somebodyBefore, pumpStart].forEach((field) => field.addEventListener('change', () => checkReadings(true)));

    return {
        isJoint,
        // Called with every change, to work out everything again.
        onChange: (listener) => { changed = listener; },
        readings: () => those().map((turn) => typed(turn, 'reading')),
        vehicles: () => all().map((turn) => part(turn, 'vehicle').value),
        show,
        fill: (turns) => {
            turns.forEach((turn) => add(turn));
            update();
        },
        read,
        // Where a message about a field of one of them belongs.
        fieldOf: (position, name) => those()[position]?.querySelector(`[data-part="${name}"]`) ?? null,
    };
}

module.exports = { setUpTurns };
