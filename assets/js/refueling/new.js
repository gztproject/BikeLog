// A new refuelling. It is saved on the device first and sent from there, so that nothing is lost without a signal
// (public/outbox.js). The form can be a copy that was kept for that (public/sw.js); what was entered since is added to it.
// Without this script the form is sent the usual way.
const outbox = require('../../../public/outbox');
const { dayOf, formatDay, parseDay } = require('../common/days');
const { isCarried, takeCarried } = require('../common/carriedShare');
const { formatAmount } = require('../common/money');
const { formatNumber, parseNumber } = require('../common/numbers');
const { passesOn, showCodes } = require('./codes');
const { setUpForm } = require('./form');
const { PREFIX, readShare, stopOf, vehicleWith } = require('./share');
const { showShots } = require('./shots');
const { currenciesAfter, figuresAfter, lastAfter, litresOf, newId, splitTurns, timeOf } = require('./stop');
const { setUpTaking } = require('./taking');
const { setUpTurns } = require('./turns');

const form = document.querySelector('.pump');
const keptStops = document.querySelector('[data-kept-stops]');
const sending = JSON.parse(form.dataset.sending);
const isKeptPage = document.documentElement.hasAttribute('data-kept');
const field = (name) => form.querySelector(`#refueling_${name}`);

// Where the refuelling takes place, as the browser tells it. One that is corrected stays where it was. What comes back says
// when that is settled, and what is known now.
function setUpPlace(stop) {
    const [latitude, longitude] = [field('latitude'), field('longitude')];
    const status = form.querySelector('#refueling-location-status');
    const summary = form.querySelector('[data-place]');
    const texts = JSON.parse(form.dataset.texts);

    let settle;
    const settled = new Promise((resolve) => { settle = resolve; });

    function show(state) {
        if (state !== 'pending') {
            settle();
        }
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
            // Without a network there are only the satellites, which take longer to find.
            timeout: isKeptPage ? 60000 : 10000,
            maximumAge: 300000,
        });
    }

    form.querySelector('#refresh-location').addEventListener('click', locate);
    if (stop) {
        show(stop.latitude === null ? 'error' : 'ready');
    } else {
        locate();
    }
    const read = ({ value }) => (value === '' ? null : Number(value));

    return { settled, now: () => ({ latitude: read(latitude), longitude: read(longitude) }) };
}

// What is typed in, as a stop at a pump.
function readStop(corrected, turns) {
    const day = parseDay(field('datetime').value);
    const now = new Date();
    const number = (name) => (field(name).disabled ? null : parseNumber(field(name).value));
    const place = (name) => (field(name).value === '' ? null : Number(field(name).value));
    const before = number('pumpStart');

    return {
        id: corrected?.id ?? newId(),
        day,
        time: corrected?.day === day ? corrected.time : day === dayOf(now) ? timeOf(now) : null,
        latitude: place('latitude'),
        longitude: place('longitude'),
        paid: number('price'),
        currency: field('currency').value,
        euros: number('euros'),
        comment: field('comment').value,
        keepsPhotos: form.querySelector('#refueling-keep-photos').checked,
        turns: [
            // Somebody before, when the pump did not begin at zero.
            ...(!before ? [] : [{ vehicle: null, name: '', odometer: null, reading: before, full: true, follows: true }]),
            ...(turns.isJoint() ? turns.read() : [{
                vehicle: field('bike').value,
                name: '',
                odometer: number('odometer'),
                reading: number('fuelQuantity'),
                full: field('isTankFull').checked,
                follows: field('isNotBreakingContinuum').checked,
            }]),
        ],
    };
}

function fillIn(stop, turns) {
    const { before, there } = splitTurns(stop.turns);
    const write = (name, value, decimals = 2) => {
        field(name).value = value === null ? '' : value.toFixed(decimals);
    };

    field('datetime').value = formatDay(stop.day);
    write('price', stop.paid);
    write('euros', stop.euros);
    field('currency').value = stop.currency;
    field('comment').value = stop.comment;
    form.querySelector('#refueling-keep-photos').checked = stop.keepsPhotos ?? false;
    field('latitude').value = stop.latitude ?? '';
    field('longitude').value = stop.longitude ?? '';
    if (before) {
        form.querySelector('#refueling-somebody-before').checked = true;
        write('pumpStart', before.reading);
    }
    if (there.length > 1) {
        turns.fill(there);
        return;
    }
    const [turn] = there;
    if ([...field('bike').options].some(({ value }) => value === turn.vehicle)) {
        field('bike').value = turn.vehicle;
    }
    write('odometer', turn.odometer, 0);
    write('fuelQuantity', turn.reading);
    field('isTankFull').checked = turn.full;
    field('isNotBreakingContinuum').checked = turn.follows;
}

// The copy that was kept shows the vehicle of the day it was kept, and knows nothing of what was entered since.
function bringUpToDate(stops, corrected) {
    const last = stops.at(-1)?.stop;
    if (!corrected) {
        const asked = window.location.pathname.split('/').at(-1);
        const wanted = isKeptPage ? [asked, last?.turns.findLast(({ vehicle }) => vehicle !== null)?.vehicle] : [];
        const option = wanted.map((id) => [...field('bike').options].find(({ value }) => value === id)).find(Boolean);
        if (option) {
            field('bike').value = option.value;
        }
        if (last) {
            field('currency').value = last.currency;
        }
    }
    reckonWith(stops.map(({ stop }) => stop));
    sortCurrencies(stops.map(({ stop }) => stop));
}

// The form begins with everybody who was at the pump the last time, unless it was opened for one vehicle.
function beginWithTheLast(stops, turns) {
    const isForOne = !window.location.pathname.endsWith('/new');
    if (isForOne || !form.hasAttribute('data-fresh')) {
        return;
    }
    const known = [...field('bike').options].map(({ value }) => value);
    const last = lastAfter(JSON.parse(form.dataset.last ?? '[]'), stops).filter(({ vehicle }) => vehicle === null || known.includes(vehicle));
    if (last.length > 1 && last.some(({ vehicle }) => vehicle !== null)) {
        turns.fill(last.map((one) => ({ ...one, odometer: null, reading: null, full: true, follows: true })));
    }
}

function sortCurrencies(stops) {
    const choice = field('currency');
    const chosen = choice.value;
    const options = new Map([...choice.options].map((option) => [option.value, option]));

    choice.append(...currenciesAfter([...options.keys()], stops).map((currency) => options.get(currency)).filter(Boolean));
    choice.value = chosen;
}

// The next refuelling of each vehicle is measured from what is still on the device.
function reckonWith(stops) {
    for (const option of field('bike').options) {
        option.dataset.figures = JSON.stringify(figuresAfter(JSON.parse(option.dataset.figures), option.value, stops));
    }
}

// Says next to each field what the server found, and above the form what belongs to none of them.
function showProblems(problems, stop, turns) {
    const alert = form.querySelector('[data-rejected]');
    // Somebody before has no fields but that of the reading.
    const first = stop.turns.length - (turns.isJoint() ? turns.readings().length : 1);
    const fields = { odometer: 'odometer', reading: 'fuelQuantity', paid: 'price', currency: 'price', euros: 'euros', day: 'datetime' };

    form.querySelectorAll('[data-problem]').forEach((message) => message.remove());
    form.querySelectorAll('.pump__row--wrong').forEach((row) => row.classList.remove('pump__row--wrong'));
    alert.hidden = problems.length === 0;
    alert.querySelector('ul').replaceChildren();

    for (const { turn, field: about, message } of problems) {
        const isOfOne = turn !== null && turn >= first && turns.isJoint();
        const name = turn !== null && turn < first ? 'pumpStart' : fields[about];
        const input = isOfOne ? turns.fieldOf(turn - first, about) : name && field(name);
        const row = input?.closest('.pump__row, .pump__turn-head, .pump__fields > div');
        const text = document.createElement(row ? 'div' : 'li');
        text.textContent = message;
        text.dataset.problem = about;
        if (row) {
            text.className = 'form-error-list';
            row.append(text);
            row.classList.toggle('pump__row--wrong', row.classList.contains('pump__row'));
            row.closest('details')?.setAttribute('open', '');
        } else {
            alert.querySelector('ul').append(text);
        }
    }
    if (problems.length > 0) {
        alert.scrollIntoView({ block: 'center' });
    }
}

// What waits on this device, in place of the form.
async function showKeptStops(state) {
    const texts = JSON.parse(keptStops.dataset.texts);
    const entries = await outbox.list(sending.user);
    const names = new Map([...field('bike').options].map(({ value, text }) => [value, text]));
    const list = keptStops.querySelector('ul');

    form.hidden = true;
    keptStops.hidden = false;
    document.body.classList.remove('has-action');
    keptStops.querySelector('[data-why]').textContent = texts[state] ?? '';
    list.replaceChildren(...entries.map(({ id, stop, isUnreadable }) => {
        const line = keptStops.querySelector('[data-line]').content.firstElementChild.cloneNode(true);
        const [what, when, why] = line.querySelectorAll('b, small');
        const turns = stop.turns.map((turn, position) => ({ ...turn, litres: litresOf(stop, position) }));
        const own = turns.find(({ vehicle }) => vehicle !== null);

        line.dataset.vehicle = JSON.parse([...field('bike').options].find(({ value }) => value === own.vehicle)?.dataset.figures ?? '{}').colour ?? '';
        what.textContent = turns.map(({ vehicle, name }) => (vehicle === null ? name || texts.somebodyElse : names.get(vehicle) ?? texts.vehicleGone)).join(', ');
        when.textContent = [
            `${formatDay(stop.day)}${stop.time ? ` ${stop.time}` : ''}`,
            ...(own.odometer === null ? [] : [`${formatNumber(own.odometer)} km`]),
            ...(outbox.isWithoutFigures(stop) ? [texts.figuresLater] : [turns.map(({ litres }) => `${formatNumber(litres, 2)} l`).join(' + ')]),
            ...(stop.paid === null ? [] : [formatAmount(stop.paid, stop.currency)]),
        ].join(', ');
        why.hidden = !isUnreadable;
        why.textContent = texts.unreadable;
        const codes = line.querySelector('[data-show-codes]');
        codes.hidden = !passesOn(stop);
        codes.addEventListener('click', () => {
            const place = line.querySelector('.waiting__codes');
            if (place.hidden) {
                showCodes(place.querySelector('[data-codes]'), stop);
            }
            place.hidden = !place.hidden;
            codes.setAttribute('aria-expanded', String(!place.hidden));
        });
        const correct = line.querySelector('[data-correct]');
        correct.textContent = outbox.isWithoutFigures(stop) ? texts.enterFigures : correct.textContent;
        correct.addEventListener('click', () => {
            window.location.hash = `correct=${id}`;
            window.location.reload();
        });
        line.querySelector('[data-discard]').addEventListener('click', async () => {
            if (window.confirm(texts.discard)) {
                await outbox.remove(id);
                await outbox.removePhotosOf(id);
                await showKeptStops(state);
            }
        });

        return line;
    }));
    if (entries.length === 0) {
        openEmptyForm();
    }
}

function openEmptyForm() {
    window.location.hash = '';
    window.location.reload();
}

// Once the connection is back, the page that is open sends them (assets/js/common/outbox.js).
window.addEventListener('bikelog-outbox', ({ detail }) => {
    if (!keptStops.hidden && detail.sent > 0) {
        window.location.assign(detail.waiting > 0 ? keptStops.dataset.waitingList : keptStops.dataset.list);
    }
});

// Another code was read while the form is open.
window.addEventListener('hashchange', () => {
    if (window.location.hash.startsWith(PREFIX)) {
        window.location.reload();
    }
});

keptStops.querySelector('[data-another]').addEventListener('click', openEmptyForm);

// A code from a joint refuelling, in the address or kept from before signing in (assets/js/common/carriedShare.js).
function findShare() {
    const hash = takeCarried() ?? window.location.hash;
    if (!hash.startsWith(PREFIX)) {
        return null;
    }
    const share = readShare(hash, [...field('currency').options].map(({ value }) => value));
    if (share === null) {
        sayOfShare('unreadable');
    }

    return share;
}

function sayOfShare(state, { figures = '', url = null } = {}) {
    const notice = document.querySelector('[data-shared]');
    const texts = JSON.parse(notice.dataset.texts);
    const link = notice.querySelector('a');

    notice.querySelector('span').textContent = texts[state].replace('%figures%', figures);
    link.hidden = url === null;
    link.textContent = texts.open;
    link.href = url ?? '';
    notice.hidden = false;
}

// A code that was read before is not recorded again. Without a connection the server sorts it out when it is sent.
async function checkShare(stop) {
    const notice = document.querySelector('[data-shared]');
    const answer = await fetch(notice.dataset.state.replace(/[^/]+$/, stop.id), { headers: { Accept: 'application/json' } })
        .then((response) => (response.ok && !response.redirected ? response.json() : null))
        .catch(() => null);

    if (answer?.state === 'recorded' || answer?.state === 'waiting') {
        const [{ reading }] = stop.turns;
        sayOfShare(answer.state, {
            figures: [`${formatNumber(reading, 2)} l`, ...(stop.paid === null ? [] : [formatAmount(stop.paid, stop.currency)])].join(', '),
            url: answer.url,
        });
        form.hidden = true;
        document.body.classList.remove('has-action');
    }

    return answer?.state === 'gone';
}

// What was saved stays on the device until there is a connection, and the page says so.
async function waitForConnection(state) {
    navigator.storage?.persist?.();
    navigator.serviceWorker?.ready.then((registration) => registration.sync?.register(outbox.SYNC)).catch(() => {});
    await showKeptStops(state);
    window.scrollTo(0, 0);
    keptStops.querySelector('h1').focus();
}

// Photos now, figures later, in place of the form.
function setUpPhotosFirst(here) {
    const place = document.querySelector('[data-taking]');
    const showForm = (isShown) => {
        form.hidden = !isShown;
        document.body.classList.toggle('has-action', isShown);
    };
    const { open } = setUpTaking(place, {
        user: sending.user,
        vehicles: field('bike'),
        here,
        currency: () => field('currency').value,
        onDone: async () => {
            const state = await outbox.sendToWait(sending.url, { user: sending.user }).catch(() => 'noConnection');
            if (state === 'sent') {
                window.location.assign(sending.waiting);
                return;
            }
            place.hidden = true;
            await waitForConnection(state === 'signedOut' ? state : 'noConnection');
        },
        onLeave: () => {
            showForm(true);
            window.scrollTo(0, 0);
        },
    });

    form.querySelector('[data-take-photos]').addEventListener('click', () => {
        showForm(false);
        open();
    });
}

// The photos of one that waits for its figures: those on the server, and those that are still here.
async function showPhotos(stop, known) {
    const here = await outbox.listPhotos(sending.user, stop.id).catch(() => []);
    const photos = [...known, ...here.filter(({ id }) => !known.some((photo) => photo.id === id)).map(({ blob }) => ({ url: URL.createObjectURL(blob) }))];

    showShots(document.querySelector('[data-shots]'), photos);
    form.querySelector('#refueling-keep-photos').closest('.pump__option').hidden = photos.length === 0;
}

// One that became refuellings already (corrects) is corrected with a connection only.
function setUpSending(corrected, turns, { corrects, late }) {
    const button = form.querySelector('.pump__save button');
    const label = button.textContent;
    const setBusy = (isBusy) => {
        button.disabled = isBusy;
        button.textContent = isBusy ? button.dataset.saving : label;
    };
    // The same one until it is saved, however often it is sent.
    let id = corrected?.id ?? newId();

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (button.disabled) {
            return;
        }
        setBusy(true);
        showProblems([], { turns: [] }, turns);

        const stop = { ...readStop(corrected, turns), id };
        const entry = { id, user: sending.user, savedAt: Date.now(), stop, ...(corrects ? { corrects } : {}), ...(late ? { late } : {}) };
        const isSaved = !corrects && await outbox.put(entry).then(() => true, () => false);
        const answer = corrects ? await outbox.post(sending.url, entry, false) : await outbox.sendFromForm(sending.url, entry);
        const isKept = isSaved && ['noConnection', 'signedOut'].includes(answer.state);
        if (isSaved && !isKept) {
            // When it stays it is sent again, and the server knows its id.
            await outbox.remove(id).catch(() => {});
        }
        if (answer.state === 'recorded' && !stop.keepsPhotos) {
            await outbox.removePhotosOf(id).catch(() => {});
        }

        if (answer.state === 'recorded') {
            window.location.assign(form.dataset.waiting && !corrects ? sending.waiting : answer.url);
        } else if (answer.state === 'rejected') {
            showProblems(answer.problems, stop, turns);
            setBusy(false);
        } else if (isKept) {
            await waitForConnection(answer.state);
        } else if (answer.state === 'noConnection') {
            // A private window of some browsers keeps nothing. The form stays as it is.
            const message = document.querySelector('.js-offline');
            message.hidden = false;
            message.scrollIntoView({ block: 'center' });
            setBusy(false);
        } else if (corrected || turns.isJoint()) {
            showProblems([{ turn: null, field: 'stop', message: JSON.parse(keptStops.dataset.texts).unreadable }], stop, turns);
            setBusy(false);
        } else {
            // The server does not know what to do with it. The usual way it can say why.
            form.submit();
        }
    });

    return { startAnew: () => { id = newId(); } };
}

(async () => {
    const listing = outbox.list(sending.user).catch(() => []);
    // With a connection there is seldom anything on the device, and the form does not wait to find out. A database that
    // does not answer must not keep it waiting either.
    const isNeededAtOnce = isKeptPage || window.location.hash !== '' || isCarried();
    const entries = isNeededAtOnce ? await Promise.race([listing, new Promise((resolve) => { setTimeout(resolve, 1000, []); })]) : [];
    const waiting = form.dataset.waiting ? JSON.parse(form.dataset.waiting) : null;
    const wanted = /^#correct=(.+)$/.exec(window.location.hash)?.[1];
    const share = waiting ? null : findShare();
    // The vehicle is chosen once the form knows of all of them.
    const shared = share && stopOf(share, sending.user, null);
    const corrected = waiting?.stop ?? entries.find(({ id }) => id === (shared?.id ?? wanted))?.stop ?? null;

    // Today where the rider is, which near midnight is not always today where the server is.
    // A form that came back to be corrected keeps the day that was entered.
    if (form.hasAttribute('data-fresh')) {
        field('datetime').value = formatDay(dayOf(new Date()));
    }
    bringUpToDate(entries.filter(({ id }) => id !== corrected?.id), corrected);
    for (const [vehicle, figures] of Object.entries(waiting?.figures ?? {})) {
        [...field('bike').options].find(({ value }) => value === vehicle).dataset.figures = JSON.stringify(figures);
    }
    if (shared) {
        const vehicles = [...field('bike').options].map(({ value, dataset }) => ({ id: value, figures: JSON.parse(dataset.figures) }));
        shared.turns[0].vehicle = vehicleWith(share.odometer, vehicles) ?? field('bike').value;
    }
    const filled = corrected ?? shared;
    const turns = setUpTurns(form, { isLate: filled !== null });
    if (filled) {
        fillIn(filled, turns);
    } else {
        beginWithTheLast(entries.map(({ stop }) => stop), turns);
    }
    setUpForm(form, { isLate: filled !== null, turns });
    ['bike', 'datetime'].forEach((name) => field(name).dispatchEvent(new Event('change', { bubbles: true })));
    const here = setUpPlace(filled);
    if (corrected) {
        showPhotos(corrected, waiting?.photos ?? []);
    }
    form.querySelector('[data-take-photos]').hidden = filled !== null;
    setUpPhotosFirst(here);
    const { startAnew } = setUpSending(filled, turns, { corrects: waiting?.corrects ?? false, late: shared !== null });
    if (waiting) {
        showProblems(waiting.problems, waiting.stop, turns);
    }
    if (shared) {
        sayOfShare('filled');
        // It was deleted since, and is wanted back.
        if (await checkShare(shared)) {
            startAnew();
        }
    }
    if (window.location.hash === '#kept' && entries.length > 0) {
        await showKeptStops('noConnection');
    }
    if (!isNeededAtOnce && !waiting && (await listing).length > 0) {
        reckonWith((await listing).map(({ stop }) => stop));
        field('bike').dispatchEvent(new Event('change', { bubbles: true }));
    }
})();
