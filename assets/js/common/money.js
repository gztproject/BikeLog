// The script's side of {{ cost|euros }} and {{ price|euros_per_litre }} (src/Twig/MoneyExtension.php): 1,234.50 € and 1.470 €.
const { formatNumber } = require('./numbers');

function formatEuros(amount) {
    return `${formatNumber(amount, 2)}\u00A0€`;
}

function formatEurosPerLitre(price) {
    return `${formatNumber(price, 3)}\u00A0€`;
}

// What stands behind an amount: € or HUF.
function currencySign(currency) {
    return isEuro(currency) ? '€' : currency;
}

function isEuro(currency) {
    return currency === 'EUR';
}

// What a litre costs in the currency it is paid in, 1.470 € or 620.1 HUF.
function formatPerLitre(price, currency) {
    return isEuro(currency) ? formatEurosPerLitre(price) : `${formatNumber(price, price < 100 ? 3 : 1)}\u00A0${currency}`;
}

// 31.06 € or 12,400 HUF, without decimals when there are none.
function formatAmount(amount, currency) {
    return isEuro(currency) ? formatEuros(amount) : `${formatNumber(amount, Number.isInteger(amount) ? 0 : 2)}\u00A0${currency}`;
}

module.exports = { currencySign, formatAmount, formatEuros, formatEurosPerLitre, formatPerLitre, isEuro };
