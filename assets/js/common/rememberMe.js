// The tick on the sign-in page that keeps a device signed in. A phone is its owner's own and is used with one hand at
// the pump, so it starts ticked there; a computer may be shared. Whatever is chosen stays when the password was mistyped.
const STORAGE_KEY = 'bikelog-stay-signed-in';

function startsTicked(chosen, isPhone) {
    return chosen === null ? isPhone : chosen === 'yes';
}

function isPhone() {
    return Boolean(window.matchMedia) && window.matchMedia('(hover: none) and (pointer: coarse), (display-mode: standalone)').matches;
}

function setUpRememberMe(box) {
    let chosen = null;
    try {
        chosen = window.sessionStorage.getItem(STORAGE_KEY);
    } catch (error) {
        // Without storage the device decides.
    }

    box.checked = startsTicked(chosen, isPhone());
    box.addEventListener('change', () => {
        try {
            window.sessionStorage.setItem(STORAGE_KEY, box.checked ? 'yes' : 'no');
        } catch (error) {
            // It holds for this attempt.
        }
    });
}

module.exports = { setUpRememberMe, startsTicked };
