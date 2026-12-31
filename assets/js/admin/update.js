const {
    describeBrokenStream,
    describeFailure,
    describeStartError,
    describeSuccess,
    failureLevel,
    fill,
} = require('./updateResult');

const STEPS = ['requirements', 'fetch', 'preflight', 'backup', 'checkout', 'composer', 'frontend', 'migrate', 'cache'];

const panel = document.querySelector('#admin-update-panel');
const { statusUrl, channelUrl, runUrl, updateToken, checkFailed, startFailed } = panel.dataset;
// The words for every way a run can end.
const TEXTS = {
    startFailed,
    startFailedStatus: panel.dataset.startFailedStatus,
    startFailedHint: panel.dataset.startFailedHint,
    startFailedForbidden: panel.dataset.startFailedForbidden,
    alreadyRunning: panel.dataset.alreadyRunning,
    connectionLost: panel.dataset.connectionLost,
    updated: panel.dataset.resultUpdated,
    unchanged: panel.dataset.resultUnchanged,
    rolledBack: panel.dataset.resultRolledBack,
    rollbackFailed: panel.dataset.resultRollbackFailed,
    migrations: panel.dataset.resultMigrations,
    backup: panel.dataset.resultBackup,
    noBackup: panel.dataset.resultNoBackup,
};

let running = false;
let outcome = 'idle';
let canStart = false;
let currentStep = null;
// The release the page offers, and the one that was running when the update started.
let targetVersion = '';
let installedVersion = '';

const find = (name) => panel.querySelector(`.js-update-${name}`);
const channelButtons = [...panel.querySelectorAll('.js-update-channel')];
const steps = [...panel.querySelectorAll('[data-step]')];
const channelWarning = find('channel-warning');
const checking = find('checking');
const summary = find('summary');
const currentVersion = find('current-version');
const latestVersion = find('latest-version');
const releaseLink = find('release-link');
const summaryText = find('summary-text');
const discardWarning = find('discard-warning');
const targetWarning = find('target-warning');
const prodWarning = find('prod-warning');
const errorBox = find('error');
const checkButton = find('check');
const startButton = find('start');
const notesCard = find('notes-card');
const notes = find('notes');
const progressCard = find('progress-card');
const progressValue = find('progress-value');
const progressBar = find('progress-bar');
const progressLabel = find('progress-label');
const runningNotice = find('running-notice');
const resultBox = find('result');
const log = find('log');
const reloadButton = find('reload');
const retryButton = find('retry');

function onLeave(event) {
    if (!running) {
        return;
    }
    event.preventDefault();
    event.returnValue = '';
}

window.addEventListener('beforeunload', onLeave);

function highlightChannel(channel) {
    channelButtons.forEach((button) => {
        const selected = button.dataset.channel === channel;
        button.classList.toggle('is-active', selected);
        button.setAttribute('aria-pressed', String(selected));
    });
}

function showChecking() {
    checking.hidden = false;
    summary.hidden = true;
    errorBox.hidden = true;
    notesCard.hidden = true;
    startButton.disabled = true;
}

function showError(message) {
    checking.hidden = true;
    summary.hidden = true;
    errorBox.hidden = false;
    errorBox.textContent = message;
    canStart = false;
    startButton.disabled = true;
}

function showLatest(version, url) {
    const label = version || '—';
    const safe = typeof url === 'string' && url.startsWith('https://github.com/gztproject/BikeLog/');

    latestVersion.hidden = safe;
    latestVersion.textContent = label;
    releaseLink.hidden = !safe;
    if (safe) {
        releaseLink.href = url;
        releaseLink.textContent = label;
    }
}

function render(data) {
    checking.hidden = true;
    highlightChannel(data.channel);
    channelWarning.hidden = data.channel !== 'prerelease';

    if (data.error) {
        showError(checkFailed);
        return;
    }

    errorBox.hidden = true;
    summary.hidden = false;
    currentVersion.textContent = data.currentVersion || '';
    showLatest(data.latestVersion, data.releaseUrl);
    notesCard.hidden = !data.notesHtml;
    notes.innerHTML = data.notesHtml || '';

    const available = Boolean(data.updateAvailable);
    targetVersion = available ? String(data.latestVersion || '') : '';
    installedVersion = String(data.currentVersion || '');
    canStart = available && Boolean(data.canUpdate);
    discardWarning.hidden = !available;
    targetWarning.hidden = !(available && data.prerelease);
    prodWarning.hidden = !(available && !data.canUpdate);
    startButton.disabled = !canStart;

    if (!data.latestVersion) {
        summaryText.textContent = panel.dataset.none;
    } else if (available) {
        summaryText.textContent = fill(panel.dataset.available, { __VERSION__: data.latestVersion });
    } else {
        summaryText.textContent = panel.dataset.upToDate;
    }
}

async function refresh(force) {
    showChecking();
    const url = new URL(statusUrl, window.location.origin);
    if (force) {
        url.searchParams.set('refresh', '1');
    }

    try {
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        if (!response.ok) {
            throw new Error(checkFailed);
        }
        render(await response.json());
    } catch (error) {
        showError(checkFailed);
    }
}

function lock(locked) {
    [...channelButtons, checkButton].forEach((button) => {
        button.disabled = locked;
    });
    if (locked) {
        startButton.disabled = true;
    }
}

function setProgress(progress, message) {
    const value = Math.max(0, Math.min(100, Number(progress) || 0));
    const text = `${value}%`;
    progressValue.textContent = text;
    progressBar.style.width = text;
    progressBar.setAttribute('aria-valuenow', String(value));
    progressLabel.textContent = message || '';
    progressLabel.hidden = !message;
}

function markStep(step, failed = false) {
    if (step && step !== 'done') {
        currentStep = step;
    }

    const index = STEPS.indexOf(step);
    steps.forEach((item) => {
        const itemIndex = STEPS.indexOf(item.dataset.step);
        if (step === 'done') {
            item.dataset.state = 'done';
            return;
        }
        if (failed && item.dataset.step === (step || currentStep)) {
            item.dataset.state = 'failed';
            return;
        }
        if (index === -1) {
            return;
        }
        if (itemIndex < index) {
            item.dataset.state = 'done';
        } else if (itemIndex === index) {
            item.dataset.state = failed ? 'failed' : 'current';
        } else {
            item.dataset.state = 'pending';
        }
    });
}

function resetProgress() {
    currentStep = null;
    steps.forEach((item) => {
        item.dataset.state = 'pending';
    });
    progressBar.dataset.state = 'running';
    runningNotice.hidden = false;
    resultBox.hidden = true;
    resultBox.replaceChildren();
    setProgress(0, '');
}

function appendLog(message) {
    log.append(`${message}\n`);
    log.scrollTop = log.scrollHeight;
}

// The outcome in words, above the steps: one paragraph per line.
function showResult(lines, level) {
    const paragraphs = lines
        .filter((line) => line && String(line).trim() !== '')
        .map((line) => {
            const paragraph = document.createElement('p');
            paragraph.textContent = line;

            return paragraph;
        });

    resultBox.replaceChildren(...paragraphs);
    resultBox.classList.remove('alert-danger', 'alert-warning', 'alert-success');
    resultBox.classList.add(`alert-${level}`);
    resultBox.hidden = paragraphs.length === 0;
}

function fail(message) {
    outcome = 'failed';
    markStep(currentStep, true);
    appendLog(message);
    showResult(String(message).split('\n'), 'danger');
    progressBar.dataset.state = 'failed';
    runningNotice.hidden = true;
}

function stepLabel(step) {
    return steps.find((item) => item.dataset.step === step)?.textContent.trim() ?? '';
}

function handleEvent(event) {
    switch (event.type) {
    case 'meta':
        installedVersion = event.currentVersion || installedVersion;
        appendLog(`Updating from ${event.currentVersion} to ${event.targetVersion}.`);
        break;
    case 'progress':
        if (event.step === 'rollback') {
            // A step failed and the script is restoring the previous release:
            // keep that step marked, the bar turns to a warning.
            markStep(currentStep, true);
            progressBar.dataset.state = 'back';
            setProgress(event.progress, panel.dataset.rollingBack || event.message);
            appendLog(event.message);
            break;
        }
        markStep(event.step);
        setProgress(event.progress, event.message);
        break;
    case 'output':
        appendLog(event.channel === 'stderr' ? `[stderr] ${event.message}` : event.message);
        break;
    case 'complete': {
        outcome = 'success';
        markStep('done');
        // The words are in the result box.
        setProgress(100, '');
        progressBar.dataset.state = 'done';
        runningNotice.hidden = true;
        showResult(describeSuccess(event, TEXTS, targetVersion), 'success');
        break;
    }
    case 'failed': {
        const lines = describeFailure(event, TEXTS, installedVersion, stepLabel);
        if (event.step) {
            currentStep = event.step;
        }
        fail(event.message || startFailed);
        // The words are in the result box; the line under the bar would only
        // repeat them.
        setProgress(event.progress, '');
        if (lines.length > 0) {
            showResult(lines, failureLevel(event));
        }
        break;
    }
    default:
        appendLog(JSON.stringify(event));
        break;
    }
}

function consumeLines(chunk) {
    String(chunk).split('\n').filter((line) => line.trim() !== '').forEach((line) => {
        try {
            handleEvent(JSON.parse(line));
        } catch (error) {
            appendLog(line);
        }
    });
}

async function stream() {
    const response = await fetch(runUrl, {
        method: 'POST',
        headers: {
            Accept: 'application/x-ndjson',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: new URLSearchParams({ token: updateToken }),
    });

    if (!response.ok) {
        throw new Error(describeStartError(response.status, TEXTS));
    }

    if (response.redirected || !(response.headers.get('Content-Type') || '').includes('ndjson')) {
        // Not the update stream: most likely the login page after the session
        // ended.
        throw new Error([startFailed, TEXTS.startFailedForbidden].filter(Boolean).join('\n'));
    }

    if (!response.body || typeof response.body.getReader !== 'function') {
        consumeLines(await response.text());
        return;
    }

    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';

    while (true) {
        const { done, value } = await reader.read();
        buffer += decoder.decode(value || new Uint8Array(), { stream: !done });
        const lines = buffer.split('\n');
        buffer = lines.pop() || '';
        consumeLines(lines.join('\n'));
        if (done) {
            break;
        }
    }

    if (buffer.trim() !== '') {
        consumeLines(buffer);
    }
}

async function start() {
    if (running || startButton.disabled) {
        return;
    }

    if (!window.confirm(fill(panel.dataset.confirm, { __VERSION__: targetVersion }))) {
        return;
    }

    running = true;
    outcome = 'running';
    lock(true);
    resetProgress();
    progressCard.hidden = false;
    reloadButton.hidden = true;
    retryButton.hidden = true;
    log.textContent = '';

    try {
        await stream();
        if (outcome === 'running') {
            // The response ended without a final event: the web server or PHP
            // worker was restarted mid-update, or the connection dropped.
            fail(TEXTS.connectionLost || startFailed);
        }
    } catch (error) {
        fail(describeBrokenStream(error, outcome === 'running' && log.textContent !== '', TEXTS));
    } finally {
        running = false;
        lock(false);
        startButton.disabled = !canStart || outcome === 'success';
        reloadButton.hidden = outcome !== 'success';
        retryButton.hidden = outcome !== 'failed';
    }
}

checkButton.addEventListener('click', () => {
    if (!running) {
        refresh(true);
    }
});

async function chooseChannel(channel) {
    if (running) {
        return;
    }

    highlightChannel(channel);
    showChecking();

    try {
        const response = await fetch(channelUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: new URLSearchParams({
                token: updateToken,
                channel,
            }),
        });

        if (!response.ok) {
            await refresh(false);
            errorBox.hidden = false;
            errorBox.textContent = checkFailed;
            return;
        }
    } catch (error) {
        showError(checkFailed);
        return;
    }

    await refresh(true);
}

channelButtons.forEach((button) => button.addEventListener('click', () => chooseChannel(button.dataset.channel)));
startButton.addEventListener('click', start);
retryButton.addEventListener('click', start);
reloadButton.addEventListener('click', () => window.location.reload());

refresh(false);
