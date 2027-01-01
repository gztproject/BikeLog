// Sends what was entered without a connection, whichever page is open, and says what became of it. Keeps the form of a
// refuelling on the phone for the next time there is none (public/sw.js).
const outbox = require('../../../public/outbox');

const PAGE_HAS_SETTLED = 1500;
const CHANGED = 'bikelog-form-changed';

// Something was saved, and the form that is kept does not know of it yet. Remembered for the next page, when this one is
// left before it has settled.
const change = {
    happened: () => { try { sessionStorage.setItem(CHANGED, '1'); } catch (error) { /* Then only this page knows. */ } },
    isOpen: () => { try { return sessionStorage.getItem(CHANGED) !== null; } catch (error) { return false; } },
    isDone: () => { try { sessionStorage.removeItem(CHANGED); } catch (error) { /* It was not remembered either. */ } },
};

function setUpOutbox(notice) {
    const { user, url, texts, links } = JSON.parse(notice.dataset.outbox);
    const isKept = document.documentElement.hasAttribute('data-kept');
    let isLeaving = false;

    function say(parts) {
        notice.replaceChildren(...parts.map(({ text, link, href }) => {
            const line = document.createElement('span');
            const anchor = document.createElement('a');
            anchor.href = href;
            anchor.textContent = link;
            line.append(`${text} `, anchor);

            return line;
        }));
        notice.hidden = parts.length === 0;
    }

    function tell({ recorded, waiting, withoutFigures = 0 }, left) {
        const count = (text, number) => text.replace('%count%', number);
        const sent = recorded + waiting;

        say([
            ...(sent > 0 ? [{ text: count(texts.sent, sent), link: texts.refresh, href: window.location.pathname + window.location.search }] : []),
            ...(withoutFigures > 0 ? [{ text: count(texts.withoutFigures, withoutFigures), link: texts.enterFigures, href: links.waiting }] : []),
            ...(waiting > withoutFigures ? [{ text: count(texts.toCorrect, waiting - withoutFigures), link: texts.correct, href: links.waiting }] : []),
            ...(left > 0 ? [{ text: count(texts.unsent, left), link: texts.show, href: links.kept }] : []),
        ]);
        window.dispatchEvent(new CustomEvent('bikelog-outbox', { detail: { sent, waiting, left } }));
    }

    async function send() {
        if (document.documentElement.hasAttribute('data-taking-photos')) {
            return;
        }
        try {
            if ((await outbox.list(user)).length > 0) {
                const result = await outbox.sendAll(url, user);
                tell(result, (await outbox.list(user)).length);
            } else if ((await outbox.listPhotos(user)).length > 0) {
                // Of refuellings that are on the server already. There is nothing to say about them.
                await outbox.sendAll(url, user);
            }
        } catch (error) {
            // A browser that keeps nothing, such as a private window, has nothing to send.
        }
    }

    window.addEventListener('online', send);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            send();
        }
    });
    navigator.serviceWorker?.addEventListener('message', async ({ data }) => {
        if (data?.type === 'outbox-sent') {
            tell(data.result, (await outbox.list(user)).length);
        }
    });
    send();

    // After the page, so that it does not wait for this. A green message says that something was saved just now.
    if (navigator.serviceWorker && !isKept) {
        const isSaved = document.querySelector('.messages .alert-success') !== null;
        if (isSaved) {
            change.happened();
        }
        setTimeout(async () => {
            const { active } = await navigator.serviceWorker.ready;
            if (isLeaving) {
                return;
            }
            active?.postMessage({ type: 'keep-form', user, language: document.documentElement.lang, isChanged: isSaved || change.isOpen() });
            change.isDone();
        }, PAGE_HAS_SETTLED);
    }

    // What is on the phone goes with the one who signs out, but not unasked.
    document.querySelector('.js-sign-out')?.addEventListener('click', async (event) => {
        event.preventDefault();
        const { href } = event.currentTarget;
        try {
            if ((await outbox.list(user)).length + (await outbox.listPhotos(user)).length > 0) {
                await outbox.sendAll(url, user);
            }
            // A refuelling that was sent can still have photos here.
            const left = new Set([...(await outbox.list(user)).map(({ id }) => id), ...(await outbox.listPhotos(user)).map(({ stop }) => stop)]);
            if (left.size > 0 && !window.confirm(texts.signOut.replace('%count%', left.size))) {
                return;
            }
            await Promise.all([...left].flatMap((id) => [outbox.remove(id), outbox.removePhotosOf(id)]));
            isLeaving = true;
            navigator.serviceWorker?.controller?.postMessage({ type: 'forget-form' });
            await window.caches?.delete(outbox.FORM);
        } catch (error) {
            // There is nothing to clear where nothing can be kept.
        }
        window.location.assign(href);
    });
}

module.exports = { setUpOutbox };
