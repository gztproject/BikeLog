// The page with the codes of a joint refuelling.
const { showCodes } = require('./codes');

const place = document.querySelector('[data-codes]');
showCodes(place, JSON.parse(place.dataset.stop));
