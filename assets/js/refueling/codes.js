// Shows a code for everybody else who was at the pump (templates/dashboard/refueling/_codes.html.twig). One is open at a
// time, so that a camera does not read that of somebody else.
const { formatAmount } = require('../common/money');
const { formatNumber } = require('../common/numbers');
const { drawCode } = require('../common/qr');
const { sharesToPassOn } = require('./share');

const passesOn = (stop) => stop.turns.some(({ vehicle }) => vehicle === null);

async function copy(text) {
    try {
        await navigator.clipboard.writeText(text);
    } catch (error) {
        // Without HTTPS there is only the old way.
        const field = document.createElement('textarea');
        field.value = text;
        document.body.append(field);
        field.select();
        document.execCommand('copy');
        field.remove();
    }
}

function showCodes(place, stop) {
    const texts = JSON.parse(place.dataset.texts);
    const template = place.querySelector('template');
    const address = new URL(place.dataset.address, window.location.href).href;

    const codes = sharesToPassOn(stop, address).map(({ name, isBefore, litres, paid, link }, position) => {
        const code = template.content.firstElementChild.cloneNode(true);
        const button = code.querySelector('button');
        const who = name || (isBefore ? texts.before : texts.somebodyElse);

        code.open = position === 0;
        code.querySelector('[data-who]').textContent = who;
        code.querySelector('[data-share]').textContent = [`${formatNumber(litres, 2)} l`, ...(paid === null ? [] : [formatAmount(paid, stop.currency)])].join(', ');
        code.querySelector('[data-picture]').append(drawCode(link, texts.code.replace('%who%', who)));
        button.textContent = navigator.share ? texts.send : texts.copy;
        button.addEventListener('click', async () => {
            if (navigator.share) {
                // It was not sent after all when this fails.
                await navigator.share({ url: link }).catch(() => {});
                return;
            }
            await copy(link);
            button.textContent = texts.copied;
        });

        return code;
    });
    // Browsers that close the others by themselves go by the name. The rest get the same from here.
    codes.forEach((code) => code.addEventListener('toggle', () => {
        if (code.open) {
            codes.filter((other) => other !== code).forEach((other) => { other.open = false; });
        }
    }));
    place.querySelector('[data-codes-list]').replaceChildren(...codes);
}

module.exports = { passesOn, showCodes };
