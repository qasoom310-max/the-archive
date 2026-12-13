/**
 * Redraw a screen that is shown again without the server being asked again.
 *
 * A page is only as new as the last time it was drawn, and three things put
 * an old one back in front of a person without drawing it:
 *
 *  - Back / Forward inside the app: Livewire (wire:navigate) puts the previous
 *    screen on from its own memory, exactly as it was left;
 *  - Back to a page that was loaded in full: the browser does the same;
 *  - coming back to the app after a while (from WhatsApp, the lock screen): a
 *    phone keeps the ERP open for days, and is never signed out for idling the
 *    way a computer is.
 *
 * On the Bookings list that meant a trip given its car and driver on the
 * booking page (or by somebody else, on another phone) still read "Assign
 * driver" after Back, and its trip number copied the old message.
 *
 * A screen opts in with `data-redraw-on-return` on an element inside its
 * Livewire component; that component is then asked to draw itself again
 * (one ordinary Livewire refresh, which keeps open dialogs and what is typed).
 * An expired sign-in reloads the page quietly (see reloadOnExpiry in app.js);
 * with no connection nothing happens and the screen stays as it was.
 */
const AWAY = 60 * 1000;

const redraw = () => {
    if (! window.Livewire) return;

    const drawn = new Set();
    document.querySelectorAll('[data-redraw-on-return]').forEach((el) => {
        const id = el.closest('[wire\\:id]')?.getAttribute('wire:id');
        if (! id || drawn.has(id)) return;
        drawn.add(id);
        try { window.Livewire.find(id)?.$refresh(); } catch (e) { /* the screen has gone */ }
    });
};

// Back / Forward, served from Livewire's memory: it says so on the way in
// (history + cached), and the screen is ready once it has "navigated".
let fromMemory = false;
document.addEventListener('livewire:navigate', (event) => {
    fromMemory = Boolean(event.detail?.history && event.detail?.cached);
});
document.addEventListener('livewire:navigated', () => {
    if (! fromMemory) return;
    fromMemory = false;
    redraw();
});

// Back to a page the browser itself kept whole.
window.addEventListener('pageshow', (event) => { if (event.persisted) redraw(); });

// Back in the app after at least a minute away.
let leftAt = 0;
document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
        leftAt = Date.now();

        return;
    }
    if (leftAt !== 0 && Date.now() - leftAt >= AWAY) redraw();
    leftAt = 0;
});
