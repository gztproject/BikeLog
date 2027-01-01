// A code from a joint refuelling opens the form, and what it says is in the part of the address after #. Who is not signed
// in, or has no vehicle yet, gets another page first, and that part would be lost on the way. This tab remembers it.
const PREFIX = '#share=';
const KEY = 'bikelog-share';

// A browser that is told to keep nothing refuses, and then the code has to be read once more.
function quietly(work) {
    try {
        return work();
    } catch (error) {
        return null;
    }
}

function carryShare() {
    if (window.location.hash.startsWith(PREFIX) && !document.querySelector('.pump')) {
        quietly(() => sessionStorage.setItem(KEY, window.location.hash));
    }
}

const isCarried = () => quietly(() => sessionStorage.getItem(KEY)) !== null;

// Puts it back in the address, so that it is still there when the page is loaded again.
function takeCarried() {
    const hash = quietly(() => sessionStorage.getItem(KEY));
    if (hash === null || window.location.hash !== '') {
        return null;
    }
    quietly(() => sessionStorage.removeItem(KEY));
    window.history.replaceState(null, '', hash);

    return hash;
}

module.exports = { carryShare, isCarried, takeCarried };
