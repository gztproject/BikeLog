// Without a signal a form stays on the screen and says so. Sent anyway, it would give way to the error of the browser,
// and what was typed in at the pump would be gone: going back does not bring it back.
function staysHere(form, isOnline) {
    return !isOnline && form.method === 'post';
}

function setUpOfflineMessage(message) {
    document.addEventListener('submit', (event) => {
        if (event.defaultPrevented || !staysHere(event.target, navigator.onLine)) {
            return;
        }

        event.preventDefault();
        message.hidden = false;
        message.scrollIntoView({ block: 'center' });
    });
    window.addEventListener('online', () => {
        message.hidden = true;
    });
}

module.exports = { setUpOfflineMessage, staysHere };
