// Finds tasks by what is typed in, whatever the capitals and the marks on its letters: "veriga cisc" finds "Čiščenje: veriga".
function plain(text) {
    return text
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}

// The tasks that have every word that is typed in, in any order. With nothing typed in, all of them.
function findTasks(tasks, text) {
    const words = plain(text).split(' ');

    return tasks.filter(({ name }) => words.every((word) => plain(name).includes(word)));
}

// The task that is called exactly this, if there is one.
function taskCalled(tasks, text) {
    return tasks.find(({ name }) => plain(name) === plain(text)) ?? null;
}

module.exports = { findTasks, taskCalled };
