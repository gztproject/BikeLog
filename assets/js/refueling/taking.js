// Photos now, figures later: takes photos of the odometer and the pump in place of the form, so that nobody waits at the
// pump. Each photo is on the device as soon as it is taken. What comes of it is a refuelling without figures, which waits
// until they are typed in next to the photos (./shots.js).
const outbox = require('../../../public/outbox');
const { dayOf, formatDay } = require('../common/days');
const { readExif } = require('../common/exif');
const { smaller } = require('../common/photos');
const { newId, timeOf } = require('./stop');

// Enough to read the figures, and little enough for a weak signal.
const SIZE = { longest: 1600, quality: 0.8 };
const USABLE = ['image/jpeg', 'image/png', 'image/webp'];
// The place is usually known long before the last photo.
const PATIENCE = 3000;

/**
 * When and where it was. A photo from the camera was taken here and now. One
 * from the gallery was taken when it says, and where it says, if it does.
 */
function whenAndWhere(photos, here) {
    const first = [...photos].sort((a, b) => `${a.day} ${a.time}`.localeCompare(`${b.day} ${b.time}`))[0];
    const placed = photos.find(({ latitude }) => latitude !== null);
    const place = photos.some(({ isFromCamera }) => isFromCamera) ? here : placed ?? { latitude: null, longitude: null };

    return { day: first.day, time: first.time, latitude: place.latitude, longitude: place.longitude };
}

async function whatItSays(file, isFromCamera) {
    const exif = isFromCamera || !file.type.includes('jpeg') ? null : readExif(await file.arrayBuffer());
    const taken = isFromCamera ? new Date() : new Date(file.lastModified);

    return {
        isFromCamera,
        day: exif?.day ?? dayOf(taken),
        time: exif?.day ? exif.time : timeOf(taken),
        latitude: exif?.latitude ?? null,
        longitude: exif?.longitude ?? null,
    };
}

/**
 * @param place     the section of the page (templates/dashboard/refueling/_taking.html.twig)
 * @param vehicles  the field of the form with the vehicles
 * @param here      gives { latitude, longitude } once the browser knows
 * @param currency  gives the currency the form is in
 * @param onDone    goes on once the refuelling without figures is on the device
 * @param onLeave   goes back to the form
 */
function setUpTaking(place, { user, vehicles, here, currency, onDone, onLeave }) {
    const find = (name) => place.querySelector(`[data-taking-${name}]`);
    const texts = JSON.parse(place.dataset.texts);
    const [list, done, problem, vehicle] = ['list', 'done', 'problem', 'vehicle'].map(find);
    const label = done.textContent;
    let id = newId();
    let photos = [];
    let working = Promise.resolve();

    const say = (text) => {
        problem.textContent = text;
        problem.hidden = text === '';
    };

    function stop(known) {
        const { day, time, latitude, longitude } = whenAndWhere(photos, known);

        return {
            id, day, time, latitude, longitude, paid: null, currency: currency(), euros: null, comment: '', keepsPhotos: false,
            turns: [{ vehicle: vehicle.value, name: '', odometer: null, reading: null, full: true, follows: true }],
        };
    }

    // Before the photo: a photo without its refuelling would belong to nothing.
    const keepStop = (known) => outbox.put({ id, user, savedAt: Date.now(), stop: stop(known) });

    function show() {
        list.replaceChildren(...photos.map(({ photo, url }, position) => {
            const shown = find('template').content.firstElementChild.cloneNode(true);
            const button = shown.querySelector('button');

            shown.querySelector('img').src = url;
            shown.querySelector('img').alt = texts.photo.replace('%number%', position + 1);
            button.setAttribute('aria-label', texts.remove.replace('%number%', position + 1));
            button.addEventListener('click', () => later(() => remove(photo)));

            return shown;
        }));
        done.disabled = photos.length === 0;
        find('when').textContent = photos.length === 0 ? '' : (({ day, time }) => `${formatDay(day)} ${time ?? ''}`)(whenAndWhere(photos, here.now()));
    }

    async function add(file, isFromCamera) {
        const says = await whatItSays(file, isFromCamera);
        const blob = await smaller(file, SIZE);
        if (!USABLE.includes(blob.type)) {
            say(texts.unusable);
            return;
        }
        const photo = newId();
        photos.push({ photo, url: URL.createObjectURL(blob), ...says });
        try {
            await keepStop(here.now());
            await outbox.putPhoto({ id: photo, stop: id, user, savedAt: Date.now(), blob });
        } catch (error) {
            photos.pop();
            say(texts.notKept);
        }
        show();
    }

    async function remove(photo) {
        await outbox.removePhoto(photo);
        photos = photos.filter((one) => one.photo !== photo);
        if (photos.length === 0) {
            await outbox.remove(id);
        }
        show();
    }

    // One after another, in the order they were asked for.
    function later(work) {
        working = working.then(work).catch(() => say(texts.notKept));

        return working;
    }

    place.querySelectorAll('input[type="file"]').forEach((input) => input.addEventListener('change', () => {
        const files = [...input.files];
        // The same photo can be chosen again.
        input.value = '';
        say('');
        files.forEach((file) => later(() => add(file, input.hasAttribute('capture'))));
    }));

    done.addEventListener('click', async () => {
        done.disabled = true;
        done.textContent = done.dataset.saving;
        await working;
        if (photos.length > 0) {
            const known = await Promise.race([here.settled, new Promise((resolve) => { setTimeout(resolve, PATIENCE); })]).then(here.now);
            await later(() => keepStop(known));
            document.documentElement.removeAttribute('data-taking-photos');
            await onDone();
        }
        done.textContent = label;
        show();
    });

    find('leave').addEventListener('click', async () => {
        await working;
        if (photos.length > 0 && !window.confirm(texts.leave)) {
            return;
        }
        for (const { photo } of photos) {
            await later(() => remove(photo));
        }
        document.documentElement.removeAttribute('data-taking-photos');
        place.hidden = true;
        onLeave();
    });

    return {
        open() {
            id = newId();
            photos = [];
            vehicle.replaceChildren(...[...vehicles.options].map(({ value, text }) => new Option(text, value, false, value === vehicles.value)));
            say('');
            show();
            place.hidden = false;
            // What is being put together is not sent until it is done (assets/js/common/outbox.js).
            document.documentElement.setAttribute('data-taking-photos', '');
            window.scrollTo(0, 0);
            place.querySelector('h1').focus();
        },
    };
}

module.exports = { setUpTaking, whenAndWhere };
