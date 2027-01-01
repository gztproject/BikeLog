// One field for a job that is not among those to tick. What is typed in finds a task; what is no task is kept in those words.
const { findTasks, taskCalled } = require('./jobSearch');

// The list of tasks and the line of text that the form sends stay where they are: this field only fills them in.
function setUpJobField(row, onChange) {
    const select = row.querySelector('select[data-job]');
    const note = row.querySelector('[data-note]');
    const notePlace = note.closest('.job__note');
    const tasks = [...select.options].filter(({ value }) => value !== '').map(({ value, text }) => ({ id: value, name: text.trim() }));
    let noteOfTask = select.value === '' ? '' : note.value;
    let choices = [];
    let active = -1;

    const field = document.createElement('input');
    field.type = 'text';
    field.className = 'form-control';
    field.autocomplete = 'off';
    field.maxLength = note.maxLength;
    field.placeholder = row.dataset.example;
    field.dataset.jobText = '';

    const list = document.createElement('ul');
    list.id = `${select.id}_choices`;
    list.className = 'job-choices';
    list.hidden = true;
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', row.dataset.what);

    Object.entries({
        role: 'combobox',
        'aria-label': row.dataset.what,
        'aria-autocomplete': 'list',
        'aria-controls': list.id,
        'aria-expanded': 'false',
    }).forEach(([name, value]) => field.setAttribute(name, value));

    function close() {
        list.hidden = true;
        active = -1;
        field.setAttribute('aria-expanded', 'false');
        field.removeAttribute('aria-activedescendant');
    }

    function open() {
        const text = field.value.trim();
        choices = findTasks(tasks, text).map((task) => ({ task, label: task.name }));
        // That it can stay as it is has to be said, or nobody would dare to leave it.
        if (text !== '' && taskCalled(tasks, text) === null) {
            choices.push({ task: null, label: row.dataset.asWritten.replace('%text%', () => text) });
        }
        list.replaceChildren(
            ...choices.map(({ task, label }, place) => {
                const choice = document.createElement('li');
                choice.id = `${list.id}_${place}`;
                choice.className = task === null ? 'job-choices__one job-choices__one--words' : 'job-choices__one';
                choice.textContent = label;
                choice.setAttribute('role', 'option');
                choice.setAttribute('aria-selected', 'false');

                return choice;
            }),
        );
        active = -1;
        field.removeAttribute('aria-activedescendant');
        list.hidden = choices.length === 0;
        field.setAttribute('aria-expanded', String(!list.hidden));
        if (!list.hidden) {
            list.scrollTop = 0;
            list.scrollIntoView({ block: 'nearest' });
        }
    }

    function move(step) {
        if (list.hidden) {
            open();
        }
        if (choices.length === 0) {
            return;
        }
        list.children[active]?.setAttribute('aria-selected', 'false');
        active = active === -1 && step < 0 ? choices.length - 1 : (active + step + choices.length) % choices.length;
        list.children[active].setAttribute('aria-selected', 'true');
        list.children[active].scrollIntoView({ block: 'nearest' });
        field.setAttribute('aria-activedescendant', list.children[active].id);
    }

    // A task has a note of its own beside it. Without a task, that line holds the words themselves.
    function settle(task) {
        if (select.value !== '') {
            noteOfTask = note.value;
        }
        select.value = task === null ? '' : task.id;
        note.value = task === null ? field.value.trim() : noteOfTask;
        notePlace.hidden = task === null;
        onChange();
    }

    function choose({ task }) {
        if (task !== null) {
            field.value = task.name;
        }
        settle(task);
        close();
    }

    field.addEventListener('input', () => {
        settle(taskCalled(tasks, field.value));
        open();
    });
    field.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            move(event.key === 'ArrowDown' ? 1 : -1);
        } else if (event.key === 'Enter' && !list.hidden) {
            // It ends the choice, and does not send the form yet.
            event.preventDefault();
            if (active === -1) {
                close();
            } else {
                choose(choices[active]);
            }
        } else if (event.key === 'Escape' && !list.hidden) {
            event.preventDefault();
            close();
        }
    });
    ['focus', 'click'].forEach((name) =>
        field.addEventListener(name, () => {
            if (list.hidden && field.value === '') {
                open();
            }
        }),
    );
    field.addEventListener('blur', close);
    // The field keeps the cursor while something is chosen with the mouse.
    list.addEventListener('mousedown', (event) => event.preventDefault());
    list.addEventListener('click', ({ target }) => {
        const place = [...list.children].indexOf(target.closest('li'));
        if (place !== -1) {
            choose(choices[place]);
        }
    });

    field.value = select.value === '' ? note.value : select.selectedOptions[0].text.trim();
    notePlace.hidden = select.value === '';
    select.hidden = true;
    select.before(field, list);

    return field;
}

module.exports = { setUpJobField };
