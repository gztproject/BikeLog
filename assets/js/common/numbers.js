// Numbers are shown the way the pages show them, 1,234.50, whatever the language of the browser.
function formatNumber(value, decimals = 0) {
    return value.toLocaleString('en-US', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    });
}

// What was typed into a number field, or null. A comma and a point both start the decimals, as they do on the server.
function parseNumber(text) {
    const typed = String(text ?? '').trim();

    return /^\d+([.,]\d*)?$/.test(typed) ? Number.parseFloat(typed.replace(',', '.')) : null;
}

module.exports = { formatNumber, parseNumber };
