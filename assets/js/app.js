// On every page: the menu of the account, messages that can be closed, the theme, the fields for a day, and being an app on a phone.
import 'bootstrap/js/dist/alert';
import 'bootstrap/js/dist/dropdown';
import './common/theme';
import './common/installed';

const { setUpDayField } = require('./common/dayField');
const { setUpOfflineMessage } = require('./common/offline');
const { setUpRememberMe } = require('./common/rememberMe');

document.querySelectorAll('.day-field__picker').forEach(setUpDayField);
document.querySelectorAll('.js-remember-me').forEach(setUpRememberMe);
document.querySelectorAll('.js-offline').forEach(setUpOfflineMessage);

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

// A form that removes something asks first: <form data-confirm="Really?">.
document.addEventListener('submit', function (event) {
    const form = event.target;
    if (form instanceof HTMLFormElement && form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
        event.preventDefault();
    }
});
