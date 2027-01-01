// What makes BikeLog an app on a phone: the worker that answers without a connection (public/sw.js), and the language
// for the page it then shows, which cannot ask the server.
const worker = document.documentElement.dataset.serviceWorker;

try {
    window.localStorage.setItem('bikelog-language', document.documentElement.lang);
} catch (error) {
    // The page is then shown in Slovenian.
}

if (worker && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register(worker).catch(() => {
            // Everything but the page shown without a connection works without it.
        });
    });
}
