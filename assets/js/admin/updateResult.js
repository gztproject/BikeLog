// How the update page puts into words what the server reported about a run.
// No DOM in here, so it can be tested on its own.

function fill(template, values) {
    return Object.keys(values).reduce(
        (text, key) => text.split(key).join(values[key]),
        String(template || '')
    );
}

function flagsOf(event) {
    return Array.isArray(event.flags) ? event.flags : [];
}

// A run that did not install the release: nothing changed, rolled back, or
// rollback incomplete. Empty when the script reported nothing about it.
function describeFailure(event, texts, installedVersion, stepLabel) {
    const flags = flagsOf(event);
    if (event.outcome === 'unchanged' && flags.includes('locked')) {
        return [texts.alreadyRunning];
    }

    const template = {
        unchanged: texts.unchanged,
        rolled_back: texts.rolledBack,
        rollback_failed: texts.rollbackFailed,
    }[event.outcome];
    if (!template) {
        return [];
    }

    const lines = [fill(template, {
        __STEP__: stepLabel(event.step) || event.step || '',
        __VERSION__: installedVersion || '',
    })];
    if (flags.includes('migrations')) {
        lines.push(texts.migrations);
        lines.push(flags.includes('backup') ? texts.backup : texts.noBackup);
    }
    if (event.detail) {
        lines.push(event.detail);
    }

    return lines.filter(Boolean);
}

// The server still runs a whole release unless the rollback itself failed.
function failureLevel(event) {
    return event.outcome === 'rollback_failed' ? 'danger' : 'warning';
}

function describeSuccess(event, texts, targetVersion) {
    const lines = [fill(texts.updated || event.message, { __VERSION__: event.version || targetVersion || '' })];
    if (flagsOf(event).includes('backup')) {
        lines.push(texts.backup);
    }

    return lines.filter(Boolean);
}

// POST /admin/update answered with an error instead of a stream.
function describeStartError(status, texts) {
    if (status === 409) {
        return texts.alreadyRunning || texts.startFailed;
    }

    const lines = [fill(texts.startFailedStatus || texts.startFailed, { __STATUS__: String(status) })];
    if (status >= 500) {
        lines.push(texts.startFailedHint);
    } else if (status === 401 || status === 403) {
        lines.push(texts.startFailedForbidden);
    }

    return lines.filter(Boolean).join('\n');
}

// The request ended without a final event. Once the script had said something
// the update was under way, so the connection was lost, whatever the error.
function describeBrokenStream(error, outputStarted, texts) {
    if (outputStarted) {
        return texts.connectionLost || texts.startFailed;
    }

    return (error && error.message) || texts.startFailed;
}

module.exports = {
    describeBrokenStream,
    describeFailure,
    describeStartError,
    describeSuccess,
    failureLevel,
    fill,
};
