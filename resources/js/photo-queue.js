// Photos the ERP serves itself (a driver's bill, a dashboard photo) are each a
// full request: sign-in check, database. The hosting account allows only 20
// new database connections a second, for every site on it together. A list
// that asked for 30 or more photos at once had the rest refused, and the
// member of staff got "500 server error" on whatever they pressed in that
// second (found 2026-12-23 on the "Bills from drivers" page).
//
// So a list's photos are asked for a few at a time, the ones on screen first,
// and one that fails is tried again. Use <x-queued-photo> in a view; it calls
// window.queuePhoto() for its picture.

const MAX_AT_ONCE = 2;
const GAP_MS = 250; // at most 4 new requests a second, whatever the list's length
const RETRY_MS = 3000;
const MAX_TRIES = 3;
const BLANK = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

const waiting = [];
let running = 0;
let lastStart = 0;
let timer = null;

function pump() {
    if (timer !== null) return;
    while (running < MAX_AT_ONCE && waiting.length > 0) {
        const wait = lastStart + GAP_MS - Date.now();
        if (wait > 0) {
            timer = setTimeout(() => { timer = null; pump(); }, wait);
            return;
        }
        const img = waiting.shift();
        // Gone from the page while it waited (the list was redrawn).
        if (img.isConnected) start(img);
    }
}

function start(img) {
    running++;
    lastStart = Date.now();
    img.dataset.photoState = 'loading';

    const settle = () => {
        img.removeEventListener('load', onLoad);
        img.removeEventListener('error', onError);
        running--;
        pump();
    };
    const onLoad = () => {
        settle();
        img.dataset.photoState = 'shown';
    };
    const onError = () => {
        settle();
        const tries = Number(img.dataset.photoTries || 0) + 1;
        img.dataset.photoTries = String(tries);
        // No broken-picture mark while it waits for its next turn.
        img.src = BLANK;
        if (tries >= MAX_TRIES) {
            img.dataset.photoState = 'failed';
            return;
        }
        img.dataset.photoState = 'waiting';
        setTimeout(() => { if (img.isConnected) { waiting.push(img); pump(); } }, RETRY_MS * tries);
    };
    img.addEventListener('load', onLoad);
    img.addEventListener('error', onError);
    img.src = img.dataset.photoSrc;
}

function enqueue(img) {
    if (img.dataset.photoState === 'loading' || img.dataset.photoState === 'shown') return;
    img.dataset.photoState = 'waiting';
    waiting.push(img);
    pump();
}

// Only what is on screen, or about to be, is asked for.
const watcher = 'IntersectionObserver' in window
    ? new IntersectionObserver((entries) => {
        for (const entry of entries) {
            if (! entry.isIntersecting) continue;
            watcher.unobserve(entry.target);
            enqueue(entry.target);
        }
    }, { rootMargin: '300px 0px' })
    : null;

window.queuePhoto = function (img) {
    if (! (img instanceof HTMLImageElement) || ! img.dataset.photoSrc || img.dataset.photoState) return;
    img.dataset.photoState = 'idle';
    if (watcher) { watcher.observe(img); } else { enqueue(img); }
};
