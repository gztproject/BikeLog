// The photos the figures are typed in from. They stay above the form while it is filled in, and a touch makes one larger.
function showShots(place, photos) {
    const strip = place.querySelector('[data-shots-strip]');
    const texts = JSON.parse(place.dataset.texts);

    strip.replaceChildren(...photos.map(({ url }, position) => {
        const shot = place.querySelector('template').content.firstElementChild.cloneNode(true);
        const button = shot.querySelector('button');
        const picture = shot.querySelector('img');

        picture.src = url;
        picture.alt = texts.photo.replace('%number%', position + 1);
        button.addEventListener('click', (event) => {
            const isLarge = button.getAttribute('aria-pressed') !== 'true';
            const before = picture.getBoundingClientRect();
            // From the keyboard it is the middle.
            const [x, y] = event.detail === 0 ? [0.5, 0.5] : [(event.clientX - before.left) / before.width, (event.clientY - before.top) / before.height];

            button.setAttribute('aria-pressed', String(isLarge));
            shot.scrollTo(x * picture.clientWidth - shot.clientWidth / 2, y * picture.clientHeight - shot.clientHeight / 2);
        });

        return shot;
    }));
    place.hidden = photos.length === 0;
}

module.exports = { showShots };
