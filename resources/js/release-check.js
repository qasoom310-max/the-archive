/**
 * Reload a page that is running code older than what is live.
 *
 * The ERP stays open on a phone for days: screens change with wire:navigate,
 * so the page is never loaded from scratch, and Alpine keeps the click
 * handlers it bound when each screen first opened. After a deploy such a page
 * goes on doing the old thing; after #84 the trip number still copied the old
 * message without the driver's links, until the page was really reloaded.
 *
 * The layout's <meta name="app-release"> is the deploy this page was loaded
 * with; every server answer carries the live one in X-App-Release
 * (App\Http\Middleware\ReleaseHeader). Once they differ the page is brought
 * up to date at a moment that loses nothing:
 *
 *  - moving to another screen: that screen is loaded in full instead of
 *    swapped in (the person is leaving this one anyway);
 *  - coming back to the app (from WhatsApp, the lock screen…): reloaded,
 *    unless something typed on this screen has not been saved yet.
 *
 * Nothing happens where the meta is missing or empty (sign-in page, local,
 * tests), and a reload for the same release is tried once only, so a page
 * that somehow keeps coming back old can never loop.
 */
const loaded = document.querySelector('meta[name="app-release"]')?.content || '';
let live = '';
let lastCheck = 0;

const note = (id) => { if (id) live = id; };
const newer = () => loaded !== '' && live !== '' && live !== loaded && !triedFor(live);

const TRIED = 'erp.releaseReload';
const triedFor = (id) => { try { return window.sessionStorage.getItem(TRIED) === id + '|' + loaded; } catch (e) { return false; } };
const markTried = () => { try { window.sessionStorage.setItem(TRIED, live + '|' + loaded); } catch (e) { /* private mode */ } };

/**
 * The fields a person has changed on this screen. Typing fires `input`, a
 * picker fires `change`; a value Livewire or Alpine puts in while drawing the
 * screen fires neither.
 *
 * Without this, every field Livewire filled in counted as "typed" (its value
 * is not the one in the page's HTML), so an existing booking's page, with its
 * passenger and places already filled, was never reloaded at all.
 */
const touched = new WeakSet();
for (const type of ['input', 'change']) {
    document.addEventListener(type, (event) => {
        if (event.target instanceof Element) touched.add(event.target);
    }, true);
}

/**
 * Something typed here that a reload would throw away: a field the person
 * changed, whose value is not what the page was drawn with. Fields Livewire
 * already sends as they change (wire:model.live: the bookings search, filters)
 * are not counted, the server has them. A field being typed in right now
 * always counts.
 */
const unsaved = () => {
    const active = document.activeElement;
    if (active && (active.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(active.tagName))) return true;

    return [...document.querySelectorAll('input, textarea, select')].some((el) => {
        if (! touched.has(el)) return false;
        if (el.disabled || el.readOnly || el.type === 'hidden' || el.type === 'search') return false;
        if ([...el.attributes].some((a) => a.name.startsWith('wire:model.live'))) return false;
        if (el.type === 'file') return el.files && el.files.length > 0;
        if (el.type === 'checkbox' || el.type === 'radio') return el.checked !== el.defaultChecked;
        if (el.tagName === 'SELECT') {
            if (el.multiple) return [...el.options].some((o) => o.selected !== o.defaultSelected);
            // No option marked selected: the browser shows the first one, which is not a change.
            const drawn = [...el.options].findLastIndex((o) => o.defaultSelected);
            return el.selectedIndex !== (drawn === -1 ? 0 : drawn);
        }

        return el.value !== el.defaultValue;
    });
};

const reloadIfSafe = () => {
    if (!newer() || unsaved()) return;
    markTried();
    window.location.reload();
};

// Any Livewire answer tells us what is live, at no extra cost.
const watchLivewire = () => window.Livewire.hook('request', ({ respond }) => {
    respond(({ response }) => note(response?.headers?.get?.('X-App-Release')));
});
if (window.Livewire) { watchLivewire(); } else { document.addEventListener('livewire:init', watchLivewire, { once: true }); }

// Leaving this screen: load the next one in full rather than swapping it in.
document.addEventListener('livewire:navigate', (event) => {
    if (!newer() || !event.detail?.url) return;
    event.preventDefault();
    markTried();
    window.location.href = event.detail.url.toString();
});

// Back in the app: ask (a HEAD on the health check, at most once a minute).
const onReturn = () => {
    if (document.hidden || loaded === '') return;
    if (newer()) { reloadIfSafe(); return; }
    if (Date.now() - lastCheck < 60 * 1000) return;
    lastCheck = Date.now();
    fetch('/up', { method: 'HEAD', cache: 'no-store', credentials: 'same-origin' })
        .then((r) => { note(r.headers.get('X-App-Release')); reloadIfSafe(); })
        .catch(() => { /* offline: try next time */ });
};
document.addEventListener('visibilitychange', onReturn);
window.addEventListener('pageshow', (e) => { if (e.persisted) onReturn(); });
