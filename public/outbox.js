// What was entered at a pump and is not on the server yet. It is in the database of the browser, so it is still there when
// the app was closed. The pages use this file (assets/js/common/outbox.js), and so does the service worker (sw.js), which
// can send it while no page is open.
(function () {
    const DATABASE = 'bikelog';
    const STORE = 'outbox';
    const PHOTOS = 'photos';
    // With a weak signal a request can hang for minutes.
    const PATIENCE = 10000;
    // A photo is a hundred times larger, and nobody waits for it.
    const PHOTO_PATIENCE = 60000;
    // A database can fail to answer at all. A refuelling is then sent without being kept first, instead of waiting for it.
    const DATABASE_PATIENCE = 3000;

    function openDatabase() {
        return new Promise((resolve, reject) => {
            const opening = indexedDB.open(DATABASE, 1);
            opening.onupgradeneeded = () => [STORE, PHOTOS].forEach((name) => opening.result.createObjectStore(name, { keyPath: 'id' }));
            opening.onsuccess = () => resolve(opening.result);
            opening.onerror = () => reject(opening.error);
            opening.onblocked = () => reject(new Error('The database is in use.'));
        });
    }

    async function inDatabase(name, mode, work, isTooLate) {
        const database = await openDatabase();
        try {
            if (isTooLate()) {
                throw new Error('Nobody waits for it any more.');
            }

            return await new Promise((resolve, reject) => {
                const transaction = database.transaction(name, mode);
                const request = work(transaction.objectStore(name));
                transaction.oncomplete = () => resolve(request.result);
                transaction.onerror = () => reject(transaction.error);
                transaction.onabort = () => reject(transaction.error);
            });
        } finally {
            database.close();
        }
    }

    async function inStore(name, mode, work) {
        let isTooLate = false;
        let timer;
        const limit = new Promise((resolve, reject) => {
            timer = setTimeout(() => {
                isTooLate = true;
                reject(new Error('The database does not answer.'));
            }, DATABASE_PATIENCE);
        });
        try {
            return await Promise.race([inDatabase(name, mode, work, () => isTooLate), limit]);
        } finally {
            clearTimeout(timer);
        }
    }

    // An entry is { id, user, savedAt, stop, late, isUnreadable }: the id is that of the stop, savedAt puts them in order, and
    // late is for one that was not entered at the pump, which can be the earlier of two on its day.
    const put = (entry) => inStore(STORE, 'readwrite', (store) => store.put(entry));
    const remove = (id) => inStore(STORE, 'readwrite', (store) => store.delete(id));

    // A photo is { id, stop, user, savedAt, blob }: the stop is the id of the one it belongs to, which can be on the server already.
    const putPhoto = (photo) => inStore(PHOTOS, 'readwrite', (store) => store.put(photo));
    const removePhoto = (id) => inStore(PHOTOS, 'readwrite', (store) => store.delete(id));

    async function listPhotos(user, stop = null) {
        const photos = await isThere() ? await inStore(PHOTOS, 'readonly', (store) => store.getAll()) : [];

        return photos.filter((photo) => (user === null || photo.user === user) && (stop === null || photo.stop === stop)).sort((a, b) => a.savedAt - b.savedAt);
    }

    const removePhotosOf = async (stop) => Promise.all((await listPhotos(null, stop)).map(({ id }) => removePhoto(id)));

    // Every page looks whether there is something, and must not make the database for that: when a page is left while it makes
    // one, Chrome never answers the next page that asks for it. So it is made when the first refuelling is saved.
    async function isThere() {
        return !indexedDB.databases || (await indexedDB.databases()).some(({ name }) => name === DATABASE);
    }

    // Those of one person, or of everybody who used this browser. The oldest first: the next one is measured from it.
    async function list(user = null) {
        const entries = await isThere() ? await inStore(STORE, 'readonly', (store) => store.getAll()) : [];

        return entries.filter((entry) => user === null || entry.user === user).sort((a, b) => a.savedAt - b.savedAt);
    }

    /**
     * Sends one entry. The state is what the server made of it (App\PumpStop\Outcome, or unreadable or somebodyElse), or
     *   noConnection  it did not get there, or nobody knows whether it did. It can be sent again: the server knows its id.
     *   signedOut     the server asks who is there
     */
    const post = (url, entry, keep) => ask(url, 'application/json', JSON.stringify({
        user: entry.user, keep, corrects: entry.corrects ?? false, late: entry.late ?? false, stop: entry.stop,
    }), PATIENCE);

    async function ask(url, type, body, patience) {
        const stop = new AbortController();
        const timer = setTimeout(() => stop.abort(), patience);
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': type, Accept: 'application/json' },
                body,
                credentials: 'same-origin',
                redirect: 'manual',
                signal: stop.signal,
            });
            if (response.type === 'opaqueredirect' || response.status === 401 || response.status === 403) {
                return { state: 'signedOut' };
            }
            if (response.status >= 500) {
                return { state: 'noConnection' };
            }
            const answer = await response.json();

            return typeof answer?.state === 'string' ? answer : { state: 'noConnection' };
        } catch (error) {
            // No signal, or an answer that is not from BikeLog, such as the page of a Wi-Fi that wants a password.
            return { state: 'noConnection' };
        } finally {
            clearTimeout(timer);
        }
    }

    /**
     * Sends entries one after another and stops at the first one that does not get through: the ones after it are
     * measured from it. What the server took is removed here.
     */
    async function deliver(entries, { send, take, refuse }) {
        const result = { recorded: 0, waiting: 0, left: 0, state: 'sent' };
        for (const [position, entry] of entries.entries()) {
            const { state } = await send(entry);
            if (state === 'recorded' || state === 'waiting') {
                result[state] += 1;
                await take(entry, state);
            } else if (state === 'unreadable') {
                result.left += 1;
                await refuse(entry);
            } else if (state === 'somebodyElse') {
                result.left += 1;
            } else {
                result.left += entries.length - position;
                result.state = state;
                break;
            }
        }

        return result;
    }

    // One at a time, whichever page or worker it is. Without HTTPS there are no locks, and the server sorts it out.
    const inTurn = (work, queue = 'bikelog-outbox') => (navigator.locks ? navigator.locks.request(queue, work) : work());

    // Photos now, figures later: there is nothing wrong with it, it is not finished yet.
    const isWithoutFigures = ({ paid, turns }) => paid === null && turns.every(({ odometer, reading }) => odometer === null && reading === null);

    async function deliverTo(url, entries) {
        let withoutFigures = 0;
        const result = await deliver(entries.filter((entry) => !entry.isUnreadable), {
            send: (entry) => post(url, entry, true),
            // When it stays it is sent again, and the server knows its id.
            take: async ({ id, stop }, state) => {
                await remove(id).catch(() => {});
                if (state === 'recorded' && !stop.keepsPhotos) {
                    await removePhotosOf(id).catch(() => {});
                }
                withoutFigures += state === 'waiting' && isWithoutFigures(stop) ? 1 : 0;
            },
            refuse: (entry) => put({ ...entry, isUnreadable: true }),
        });

        return { ...result, withoutFigures };
    }

    // Each after its stop. One that the server has no use for any more goes as well.
    async function deliverPhotos(url, user) {
        const waiting = new Set((await list()).map(({ id }) => id));
        for (const photo of (await listPhotos(user)).filter(({ stop }) => !waiting.has(stop))) {
            const { state } = await ask(`${url}/${photo.stop}/photos/${photo.id}`, photo.blob.type, photo.blob, PHOTO_PATIENCE);
            if (!['kept', 'notWanted', 'unreadable'].includes(state)) {
                return state;
            }
            await removePhoto(photo.id);
        }

        return 'sent';
    }

    // Sends all there is. What does not fit stays on the server, to be corrected.
    // Photos take long with a weak signal, so they have a queue of their own: the next refuelling does not wait for them.
    async function sendAll(url, user = null) {
        const result = await inTurn(async () => deliverTo(url, await list(user)));

        return result.state === 'sent' ? { ...result, state: await inTurn(() => deliverPhotos(url, user), 'bikelog-photos') } : result;
    }

    // Sends what was put together just now, to be finished later. Its photos follow from the next page.
    const sendToWait = (url, entry) => inTurn(async () => (await deliverTo(url, await list(entry.user))).state);

    // Sends what was entered just now, after what was there before. What does not fit comes back, to be corrected at once.
    const sendFromForm = (url, entry) => inTurn(async () => {
        const before = (await list(entry.user).catch(() => [])).filter((one) => one.id !== entry.id);
        const { state } = await deliverTo(url, before);

        return state === 'sent' ? post(url, entry, false) : { state };
    });

    const outbox = { deliver, isWithoutFigures, list, listPhotos, post, put, putPhoto, remove, removePhoto, removePhotosOf, sendAll, sendFromForm, sendToWait, SYNC: 'bikelog-outbox', FORM: 'bikelog-form' };
    if (typeof module === 'object') {
        module.exports = outbox;
    } else {
        self.outbox = outbox;
    }
})();
