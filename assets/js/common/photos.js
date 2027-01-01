// A photo from a phone has several megabytes, far more than it takes to read a receipt, and it can say where it was
// taken. Before it is sent it is drawn anew, smaller: <input type="file" data-photos>. Without this the photo goes
// out as it is.
const LONGEST_SIDE = 2000;
const QUALITY = 0.85;
const DRAWN = ['image/jpeg', 'image/png', 'image/webp'];
// A small file that is no larger than needed is left as it is.
const SMALL = 300 * 1024;

function fitInto(width, height, longest = LONGEST_SIDE) {
    const scale = Math.min(1, longest / Math.max(width, height));

    return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) };
}

function nameAsJpeg(name) {
    return `${name.replace(/\.[^.]*$/, '') || 'photo'}.jpg`;
}

async function smaller(file, { longest = LONGEST_SIDE, quality = QUALITY } = {}) {
    if (!DRAWN.includes(file.type)) {
        return file;
    }

    try {
        const photo = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const size = fitInto(photo.width, photo.height, longest);
        // A JPEG is always drawn anew: it is the kind that says where it was taken.
        if (file.type !== 'image/jpeg' && file.size <= SMALL && size.width === photo.width) {
            return file;
        }

        const canvas = Object.assign(document.createElement('canvas'), size);
        const context = canvas.getContext('2d');
        // What is see-through would turn black.
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, size.width, size.height);
        context.drawImage(photo, 0, 0, size.width, size.height);
        const drawn = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));

        return drawn ? new File([drawn], nameAsJpeg(file.name), { type: 'image/jpeg' }) : file;
    } catch {
        return file;
    }
}

function setUpPhotos(input) {
    let working = null;

    input.addEventListener('change', () => {
        const chosen = [...input.files];
        const work = Promise.all(chosen.map((file) => smaller(file))).then((files) => {
            // Something else may have been chosen in the meantime.
            if (working === work) {
                const sent = new DataTransfer();
                files.forEach((file) => sent.items.add(file));
                input.files = sent.files;
                working = null;
            }
        });
        working = work;
    });

    // Whoever is quicker than that waits for it. A form that was stopped for another reason stays where it is.
    input.form.addEventListener('submit', (event) => {
        if (working && !event.defaultPrevented) {
            event.preventDefault();
            const button = event.submitter;
            working.catch(() => {}).then(() => {
                working = null;
                input.form.requestSubmit(button);
            });
        }
    });
}

module.exports = { fitInto, nameAsJpeg, setUpPhotos, smaller };
