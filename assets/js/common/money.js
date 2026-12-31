// The script's side of {{ cost|euros }} and {{ price|euros_per_litre }} (src/Twig/MoneyExtension.php): 1,234.50 € and 1.470 €.
const { formatNumber } = require('./numbers');

function formatEuros(amount) {
    return `${formatNumber(amount, 2)}\u00A0€`;
}

function formatEurosPerLitre(price) {
    return `${formatNumber(price, 3)}\u00A0€`;
}

module.exports = { formatEuros, formatEurosPerLitre };
