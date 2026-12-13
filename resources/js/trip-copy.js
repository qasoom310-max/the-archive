/**
 * Copying to the clipboard, and the trip number that copies a trip's message.
 *
 * Kept apart from app.js so it can be run, and tested, outside a browser: it
 * needs no Alpine. tests/js/trip-copy.test.mjs presses the button against a
 * stand-in browser (a clipboard that refuses, a server that cannot be reached).
 * app.js hands both objects to Alpine as its `clip` and `limoTrip` stores.
 */

export const clip = {
    copy(text) {
        if (!text) return;

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).catch(() => {});
            return;
        }

        this.copyTheOldWay(text);
    },

    /** Plain HTTP, or a browser with no clipboard API. True when it took. */
    copyTheOldWay(text) {
        const area = document.createElement('textarea');
        area.value = text;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        let took = false;
        try { took = document.execCommand('copy'); } catch (e) { /* ignore */ }
        document.body.removeChild(area);

        return took;
    },

    /**
     * Copy text that is in hand, and say whether the clipboard took it.
     * Call it inside the tap (see copyWhenReady).
     */
    async copyNow(text) {
        if (typeof text !== 'string' || text === '') return false;

        if (navigator.clipboard && window.isSecureContext) {
            try {
                await navigator.clipboard.writeText(text);

                return true;
            } catch (e) { /* refused: the old way is tried next */ }
        }

        return this.copyTheOldWay(text);
    },

    /**
     * Copy text that is still on its way (asked of the server on the
     * press). Resolves true only when the clipboard really took it, and
     * false — the clipboard left as it was — when the text never came,
     * came empty, or the browser refused.
     *
     * Call it INSIDE the tap. A phone lets a page write to the clipboard
     * only during the tap itself: waiting for the answer and writing
     * afterwards is outside it, and an iPhone refuses. So the clipboard is
     * handed the promise now and takes the text when it lands.
     */
    async copyWhenReady(pending) {
        const text = Promise.resolve(pending).then((value) => {
            if (typeof value !== 'string' || value === '') throw new Error('Nothing to copy.');

            return value;
        });
        // Read below on more than one path; never an unhandled rejection.
        text.catch(() => {});

        if (navigator.clipboard && window.isSecureContext) {
            if (typeof window.ClipboardItem === 'function' && navigator.clipboard.write) {
                const blob = text.then((value) => new Blob([value], { type: 'text/plain' }));
                blob.catch(() => {});
                try {
                    await navigator.clipboard.write([new window.ClipboardItem({ 'text/plain': blob })]);

                    return true;
                } catch (e) {
                    // An older browser that takes no promise here, or one
                    // that refused: the plain way is tried next.
                }
            }

            try {
                await navigator.clipboard.writeText(await text);

                return true;
            } catch (e) { /* refused, or nothing to copy */ }
        }

        try {
            return this.copyTheOldWay(await text);
        } catch (e) {
            return false;
        }
    },
};

// The trip-number button (limousine::partials.trip-copy-button). The copying
// itself lives in `clip` above, in one place.
export const limoTrip = {
    /**
     * A trip number was pressed: copy the trip's message as it stands NOW.
     *
     * The message is never in the page. It used to be, and a page can be
     * far older than the trip: a phone keeps the ERP open for days (and is
     * never signed out for idling, as a computer is), Back puts the
     * previous screen on from memory, and somebody else may have named the
     * driver since. Copying what the page held sent drivers the old full
     * message with no links. So the press asks the server (data-copy-url)
     * and copies the answer. When the server cannot be asked nothing is
     * copied and the button says so: there is nothing old to fall back on.
     *
     * `state` is the button's own { busy, done, failed, kind }; `kind`
     * says which message was copied ('driver': his link message; 'full':
     * the full details, no driver is linked), and the button shows it.
     * `wire` is its Livewire screen, redrawn when the answer shows the
     * page is behind the trip (data-copy-version), so the row catches up.
     */
    press(el, state, wire) {
        if (state.busy) return;
        state.busy = true;
        state.done = false;
        state.failed = false;

        const finish = (took) => {
            state.busy = false;
            state.done = took;
            state.failed = ! took;
            clearTimeout(el._tripCopyShown);
            // "No driver linked" is news to the person: it stays up longer.
            const shown = took ? (state.kind === 'driver' ? 1500 : 3000) : 4000;
            el._tripCopyShown = setTimeout(() => { state.done = false; state.failed = false; }, shown);
        };

        // The answer came a moment ago but the browser would not take it
        // (see below): this press copies it at once, inside the tap, the
        // way every browser allows.
        const kept = el._tripCopyKept;
        el._tripCopyKept = null;
        if (kept && Date.now() - kept.at < 30000) {
            state.kind = kept.kind;
            clip.copyNow(kept.text).then(finish);

            return;
        }

        let answered = '';
        let behind = false;
        let reload = false;
        const giveUp = new AbortController();
        const timer = setTimeout(() => giveUp.abort(), 10000);

        const text = fetch(el.dataset.copyUrl, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            cache: 'no-store',
            signal: giveUp.signal,
        }).then((response) => {
            // Signed out, or the browser now works in another database:
            // this page is no longer anybody's, so it is loaded again.
            reload = [401, 409, 419].includes(response.status);
            // The trip was deleted, or is held back now: the row is wrong.
            behind = [403, 404].includes(response.status);
            if (! response.ok) throw new Error('HTTP ' + response.status);

            return response.json();
        }).then((answer) => {
            answered = typeof answer.text === 'string' ? answer.text : '';
            state.kind = answer.kind === 'driver' ? 'driver' : 'full';
            // No message at all: the trip is held back from this person
            // now, and the page should not be offering it either.
            behind = answered === '' || answer.version !== el.dataset.copyVersion;

            return answered;
        });

        clip.copyWhenReady(text).then((took) => {
            clearTimeout(timer);

            // The message is here and only the browser refused: one that
            // will not wait for an answer inside a tap. It is kept for
            // half a minute, and "press again" copies it straight away.
            if (! took && answered !== '') el._tripCopyKept = { text: answered, kind: state.kind, at: Date.now() };

            finish(took);

            if (reload) {
                window.location.reload();
            } else if (behind && wire) {
                try { wire.$refresh(); } catch (e) { /* the screen has gone */ }
            }
        });
    },
};
