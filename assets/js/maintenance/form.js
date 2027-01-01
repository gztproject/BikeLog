// The form of a service, new or corrected: ticks open their cost and note, and the total follows what is typed in.
const { formatEuros } = require('../common/money');
const { nextPlace, totalCost } = require('./checklist');
const { setUpJobField } = require('./jobField');

function setUpForm(form) {
    const find = (selector) => form.querySelector(selector);
    const all = (selector) => [...form.querySelectorAll(selector)];
    const list = find('[data-jobs]');
    const message = find('[data-message]');
    const total = find('[data-total]');
    const comment = find('textarea');

    const inJob = (job, selector) => job.closest('.job').querySelector(selector);
    // What is not ticked is a task from the list, or words for what is not on it.
    const isDone = (job) => (job.type === 'checkbox' ? job.checked : job.value !== '' || inJob(job, '[data-note]').value.trim() !== '');

    function refresh() {
        total.textContent = formatEuros(totalCost(all('[data-cost]:enabled').map((field) => field.value)));
        if (!message.hidden) {
            check();
        }
    }

    // A service with nothing done, nothing paid and nothing noted says nothing.
    function check() {
        const said =
            all('[data-job]').some(isDone) ||
            totalCost(all('[data-cost]:enabled').map((field) => field.value)) > 0 ||
            comment.value.trim() !== '';
        message.hidden = said;
        message.textContent = said ? '' : form.dataset.nothing;

        return said;
    }

    function addJob() {
        const place = nextPlace(all('[data-job]').map((job) => job.name));
        find('[data-add-before]').insertAdjacentHTML('beforebegin', list.dataset.prototype.replace(/__name__/g, place));

        return setUpJobField(find('[data-add-before]').previousElementSibling, refresh);
    }

    // One that was added and then not needed.
    function removeEmptyJobs() {
        all('[data-other-job] [data-job]')
            .filter((job) => !isDone(job) && inJob(job, '[data-cost]').value.trim() === '')
            .forEach((job) => job.closest('.job').remove());
    }

    list.addEventListener('change', ({ target }) => {
        if (target.matches('input[data-job]')) {
            ['[data-cost]', '[data-note]'].forEach((selector) => {
                inJob(target, selector).disabled = !target.checked;
            });
        }
        refresh();
    });
    list.addEventListener('input', refresh);
    comment.addEventListener('input', refresh);
    list.addEventListener('click', ({ target }) => {
        if (target.closest('[data-add-job]')) {
            addJob().focus();
        } else if (target.closest('[data-remove-job]')) {
            target.closest('.job').remove();
            find('[data-add-job]').focus();
            refresh();
        }
    });
    form.addEventListener('submit', (event) => {
        if (!check()) {
            event.preventDefault();
            find('input[data-job], [data-job-text], [data-add-job]').focus();
            message.scrollIntoView({ block: 'center' });
        } else {
            removeEmptyJobs();
        }
    });
    // A field that has to be corrected must not stay folded away.
    form.addEventListener('invalid', (event) => event.target.closest('details')?.setAttribute('open', ''), true);

    all('[data-other-job]').forEach((row) => setUpJobField(row, refresh));
    // Without a plan and a history there is nothing to tick.
    if (!find('[data-job]')) {
        addJob();
    }
    refresh();
}

module.exports = { setUpForm };
