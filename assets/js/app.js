// On every page: the menu of the account, messages that can be closed, the theme, the fields for a day, and being an app on a phone.
import 'bootstrap/js/dist/alert';
import 'bootstrap/js/dist/dropdown';
import './common/theme';
import './common/installed';

const { carryShare } = require('./common/carriedShare');
const { setUpDayField } = require('./common/dayField');
const { setUpOfflineMessage } = require('./common/offline');
const { setUpOutbox } = require('./common/outbox');
const { setUpPhotos } = require('./common/photos');
const { setUpRememberMe } = require('./common/rememberMe');

carryShare();
document.querySelectorAll('.day-field__picker').forEach(setUpDayField);
document.querySelectorAll('input[type="file"][data-photos]').forEach(setUpPhotos);
document.querySelectorAll('.js-remember-me').forEach(setUpRememberMe);
document.querySelectorAll('.js-offline').forEach(setUpOfflineMessage);
document.querySelectorAll('.js-outbox').forEach(setUpOutbox);

(function initUpdateBadge() {
    const badgeLink = document.querySelector('.js-update-badge');
    if (!badgeLink) {
        return;
    }

    const statusUrl = badgeLink.getAttribute('data-status-url');
    const dot = badgeLink.querySelector('.js-update-badge-dot');
    if (!statusUrl || !dot) {
        return;
    }

    fetch(statusUrl, { headers: { Accept: 'application/json' } })
        .then((response) => (response.ok ? response.json() : null))
        .then((data) => {
            if (data && data.updateAvailable) {
                dot.hidden = false;
            }
        })
        .catch(() => {
            // Badge is optional; failures stay silent.
        });
})();

// Among many tabs the chosen one can be out of sight at first.
document.querySelectorAll('.vehicle-tabs, .cover__tabs').forEach((tabs) => {
    const chosen = tabs.querySelector('[aria-current]');
    if (chosen) {
        tabs.scrollLeft = chosen.offsetLeft - tabs.offsetLeft - (tabs.clientWidth - chosen.offsetWidth) / 2;
    }
});

// What can be printed has a button for it, and what it shows follows its ticks: <form data-at-once>.
document.querySelectorAll('[data-print]').forEach((button) => button.addEventListener('click', () => window.print()));
document.querySelectorAll('form[data-at-once]').forEach((form) => form.addEventListener('change', () => form.submit()));

// A link to pass on: <button data-copy="id of its field" data-copied="Copied">. Without HTTPS there is only the old way to copy.
document.querySelectorAll('[data-copy]').forEach((button) => button.addEventListener('click', async () => {
    const field = document.getElementById(button.dataset.copy);
    field.select();
    try {
        await navigator.clipboard.writeText(field.value);
    } catch (error) {
        if (!document.execCommand('copy')) {
            return;
        }
    }
    button.textContent = button.dataset.copied;
}));

// A form that removes something asks first: <form data-confirm="Really?">. Without a signal it stays where it is, unasked.
document.addEventListener('submit', function (event) {
    const form = event.target;
    if (!event.defaultPrevented && form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
        event.preventDefault();
    }
});
