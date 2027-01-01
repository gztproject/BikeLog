// The page that explains how to put BikeLog on a phone. On a phone it shows the instructions for that kind only.
const { platformOf } = require('./platform');

const platform = platformOf(navigator.userAgent, navigator.maxTouchPoints);
if (platform) {
    document.querySelectorAll('[data-platform]').forEach((part) => {
        part.hidden = part.dataset.platform !== platform;
    });
}

const installed = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
document.querySelectorAll('[data-installed]').forEach((part) => {
    part.hidden = (part.dataset.installed === 'yes') !== installed;
});

// Chrome and Edge hand over their own question; other browsers have it in a menu, which the text describes.
const button = document.querySelector('.js-install');
window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    button.hidden = false;
    button.onclick = async () => {
        // It can be asked once.
        button.hidden = true;
        await event.prompt();
    };
});
window.addEventListener('appinstalled', () => {
    button.hidden = true;
});
