// The script's side of {{ cost|euros }} (src/Twig/MoneyExtension.php): 1,234.50 €.
const AMOUNT = new Intl.NumberFormat('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function formatEuros(amount) {
    return `${AMOUNT.format(amount)}\u00A0€`;
}

module.exports = { formatEuros };
