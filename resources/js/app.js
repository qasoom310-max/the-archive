import './bootstrap';
import './receipt-printer';

/**
 * A press the server refused: an expired page (419, stale token) or a press
 * that ended at an address that cannot be opened that way (405).
 *
 * Livewire's own answer is a dark dialog with the server's error page inside
 * it; for a 405 that page said "This page cannot be opened directly" with a
 * button to the dashboard, in the middle of somebody's work. The first fix
 * reloaded the page, which threw away what was typed.
 *
 * Now the page stays exactly as it is: it asks /page-token for a fresh token,
 * puts it where Livewire reads it, and says to press again. Only a person who
 * is really signed out is reloaded (that lands on the sign-in screen). Loaded
 * by both layouts.
 */
const setToken = (token) => {
    document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token);
    document.querySelectorAll('[data-csrf]').forEach((el) => el.setAttribute('data-csrf', token));
    if (window.livewireScriptConfig) window.livewireScriptConfig.csrf = token;
};
const sayPressAgain = () => {
    const text = document.querySelector('meta[name="press-again"]')?.content || 'Press it again.';
    document.getElementById('erp-press-again')?.remove();
    const box = document.createElement('div');
    box.id = 'erp-press-again';
    box.setAttribute('role', 'status');
    box.textContent = text;
    box.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:2147483000;max-width:90vw;'
        + 'padding:12px 18px;border-radius:10px;background:#111827;color:#fff;border:2px solid #F5EF1A;'
        + 'font:600 15px/1.4 system-ui,sans-serif;box-shadow:0 8px 30px rgba(0,0,0,.35);text-align:center';
    document.body.appendChild(box);
    window.setTimeout(() => box.remove(), 6000);
};
const renewOnRefusal = () => window.Livewire.hook('request', ({ respond, fail }) => {
    let went = '';
    respond(({ response }) => {
        try { went = (response.redirected ? 'redirected ' : '') + new URL(response.url).pathname; } catch (e) { /* unknown */ }
    });
    fail(({ status, preventDefault }) => {
        if (status !== 419 && status !== 405) return;
        preventDefault();
        fetch('/page-token?why=' + status + '&went=' + encodeURIComponent(went), {
            credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
        })
            .then((r) => (r.ok ? r.json() : Promise.reject(new Error('refused'))))
            .then((data) => {
                if (! data.signed_in || ! data.token) { window.location.reload(); return; }
                setToken(data.token);
                sayPressAgain();
            })
            // No connection: stay on the page, nothing typed is lost.
            .catch(() => sayPressAgain());
    });
});
if (window.Livewire) { renewOnRefusal(); } else { document.addEventListener('livewire:init', renewOnRefusal, { once: true }); }
import './app-install';
import './release-check';
import './redraw-on-return';
import './photo-queue';
import { clip, limoTrip } from './trip-copy';
import { pictureUpload } from './picture-upload';

/**
 * Bring the first field that failed validation into view and focus it.
 *
 * Livewire renders the inline `@error` message but leaves the viewport put,
 * so on a tall form a required field below the fold makes "Save" look like it
 * did nothing. A component's `ScrollsToFirstError::validateFocusing()` dispatches
 * `scroll-to-error` with the failing field's name; the layout forwards it here.
 *
 * The field name matches a control's `wire:model` (any modifier) value —
 * including nested keys like `legs.0.start_at`. We scan real form controls so
 * the modifier list never has to be enumerated.
 */
window.scrollToFieldError = function (field) {
    if (!field) return;

    let target = null;
    for (const el of document.querySelectorAll('input, select, textarea')) {
        for (const attr of el.attributes) {
            if ((attr.name === 'wire:model' || attr.name.startsWith('wire:model.')) && attr.value === field) {
                target = el;
                break;
            }
        }
        if (target) break;
    }
    if (!target) return;

    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    target.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
    // Focus once the smooth scroll has settled; preventScroll so focus itself
    // doesn't yank the viewport a second time. Guard focus() for odd controls.
    window.setTimeout(() => {
        try { target.focus({ preventScroll: true }); } catch (e) { /* not focusable */ }
    }, reduce ? 0 : 300);
};

/**
 * Engine ListView column-picker drag-to-reorder. Wired via the inline
 * `x-data="listColumnPicker"` on the picker's <ul> in
 * resources/views/livewire/views/list-view.blade.php.
 *
 * Plain HTML5 drag-and-drop — avoids pulling in Sortable.js (one less
 * npm dep to install on Hostinger, where heavy packages have hit AV
 * file-lock issues before).
 *
 * The picker <ul> sits inside a `wire:ignore` container so the drag
 * listeners stay live across `toggleColumn` round-trips. The container
 * is wrapped in `x-show="open"` but x-show uses `display:none` — the
 * element stays in the DOM, so init runs once on mount and our
 * listeners are ready by the time the user opens the dropdown.
 *
 * On drop, posts the new field-order array to Livewire's
 * `reorderColumns` action which persists it per (user, model) in
 * `user_view_preferences`.
 *
 * IMPORTANT: capture `wire` via closure — do NOT store it on `this`.
 * Alpine wraps `this`-stored values in its own reactivity proxy, which
 * intercepts `.call(...)` on the underlying $wire proxy and ends up
 * invoking Vue's internal `__v_raw` accessor as a Livewire method name
 * (→ MethodNotFoundException, 500). Closure capture keeps the $wire
 * reference unwrapped.
 */
/**
 * Lift a rendered `<table>`'s text (tab-separated cells, newline rows) into
 * the clipboard — the shared mechanism behind every "Copy" export button.
 *
 * Client-side on purpose: it copies exactly the page being looked at, and
 * needs no endpoint. Falls back to execCommand because clipboard.writeText
 * requires a secure context, which a plain-HTTP intranet install may not be.
 */
function copyTableById(tableId, onDone) {
    const table = document.getElementById(tableId);
    if (!table) return;

    // Ticked rows (data-row-selected="1") narrow the copy to just those, the
    // way they narrow the downloads; with none ticked the whole table goes.
    // Cells marked data-copy-skip (the checkbox column) never go.
    const rows = [...table.querySelectorAll('tr')];
    const ticked = rows.filter((tr) => tr.dataset.rowSelected === '1');
    const wanted = ticked.length
        ? rows.filter((tr) => tr.closest('thead') || ticked.includes(tr))
        : rows;
    const text = wanted
        .map((tr) => [...tr.querySelectorAll('th,td')]
            .filter((cell) => !cell.hasAttribute('data-copy-skip'))
            .map((cell) => cell.innerText.replace(/\s+/g, ' ').trim())
            .join('\t'))
        .join('\n');

    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(onDone).catch(() => {});
        return;
    }

    const area = document.createElement('textarea');
    area.value = text;
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    try { document.execCommand('copy'); onDone(); } catch (e) { /* ignore */ }
    document.body.removeChild(area);
}

document.addEventListener('alpine:init', () => {
    // Pictures on a form before it is sent (IT Department tasks): see picture-upload.js.
    window.Alpine.data('pictureUpload', pictureUpload);

    /**
     * POS camera barcode scanner. Wired via `x-data="barcodeScanner($wire)"`
     * on the search-bar wrapper in the POS terminal. The scan icon opens a
     * camera overlay; ZXing decodes 1D/2D barcodes from the video stream and
     * each hit calls the Livewire `scanBarcode(code)` action, which adds the
     * matching product to the cart (Odoo-style continuous scanning).
     *
     * ZXing is loaded on-demand (`import()` → its own Vite chunk) so it never
     * weighs on the initial terminal load — only the first time a cashier
     * taps the scan icon. Works on iOS Safari / Android / desktop (a single
     * decoder path, no reliance on the patchy native BarcodeDetector API).
     *
     * `wire` is closure-captured (NOT stored on `this`) — Alpine's reactive
     * proxy would wrap it and break `$wire` method calls (see listColumnPicker).
     */
    window.Alpine.data('barcodeScanner', (wire) => ({
        open: false,
        starting: false,
        error: '',          // '' | 'perm' | 'nocam' | 'other'
        errorDetail: '',
        lastMsg: '',
        lastOk: true,
        _controls: null,
        _lastCode: '',
        _lastAt: 0,

        async openScanner() {
            this.open = true;
            this.starting = true;
            this.error = '';
            this.errorDetail = '';
            this.lastMsg = '';
            try {
                const { BrowserMultiFormatReader } = await import('@zxing/browser');
                const reader = new BrowserMultiFormatReader();
                this._controls = await reader.decodeFromConstraints(
                    { video: { facingMode: { ideal: 'environment' } } },
                    this.$refs.video,
                    (result) => { if (result) this.handle(result.getText()); },
                );
            } catch (e) {
                const name = e && e.name ? e.name : '';
                if (name === 'NotAllowedError' || name === 'SecurityError') {
                    this.error = 'perm';
                } else if (name === 'NotFoundError' || name === 'OverconstrainedError') {
                    this.error = 'nocam';
                } else {
                    this.error = 'other';
                    this.errorDetail = (e && e.message) ? e.message : String(e);
                }
            } finally {
                this.starting = false;
            }
        },

        handle(code) {
            const text = (code || '').trim();
            if (text === '') return;
            const now = Date.now();
            // Continuous decode fires every frame the barcode is in view —
            // ignore the same code seen again within 1.2s so one presentation
            // adds the product once.
            if (text === this._lastCode && (now - this._lastAt) < 1200) return;
            this._lastCode = text;
            this._lastAt = now;
            this.beep();
            wire.scanBarcode(text);
        },

        // Server feedback (Livewire dispatches after resolving the code).
        onHit(name) { this.lastOk = true; this.lastMsg = name; },
        onMiss(code) { this.lastOk = false; this.lastMsg = code; },

        close() {
            try { if (this._controls) this._controls.stop(); } catch (e) { /* already stopped */ }
            this._controls = null;
            this.open = false;
        },

        beep() {
            try {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                if (!Ctx) return;
                const ctx = new Ctx();
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.frequency.value = 1320;
                osc.connect(gain);
                gain.connect(ctx.destination);
                gain.gain.setValueAtTime(0.06, ctx.currentTime);
                osc.start();
                osc.stop(ctx.currentTime + 0.08);
                osc.onended = () => ctx.close();
            } catch (e) { /* audio optional */ }
        },
    }));

    /**
     * Video uploader (rental handover / return videos). Wired via
     * `x-data="streamVideoUpload('handover_video_url', $wire, 'local')"`.
     * `mode` comes from config('erp.video_storage'):
     *   'local'      - this server, in 2 MB chunks (VideoUploadController), so a
     *                  long phone video never trips the host's upload limit;
     *   'cloudflare' - STRAIGHT to Cloudflare (a one-time upload URL minted by
     *                  our server), never through the ERP server.
     * On success it writes the video's public URL into the Livewire property
     * named by `target`.
     *
     * `wire` is closure-captured (see the note above) — never stored on `this`.
     */
    window.Alpine.data('streamVideoUpload', (target, wire, mode = 'local') => ({
        target,
        uploading: false,
        progress: 0,
        error: '',

        clear() {
            wire.set(this.target, '');
        },

        async pick(event) {
            const file = event.target.files[0];
            if (!file) return;

            this.error = '';
            this.uploading = true;
            this.progress = 0;

            try {
                const csrf = document.querySelector('meta[name=csrf-token]').content;

                if (mode !== 'cloudflare') {
                    await wire.set(this.target, await this.sendLocal(file, csrf));
                    return;
                }

                // 1) Mint a one-time direct-upload URL from our server.
                const res = await fetch('/app/stream/upload-url', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({ name: file.name }),
                });
                const data = await res.json();
                if (!res.ok) throw new Error(data.error || 'Could not start the upload.');

                // 2) Upload the file directly to Cloudflare (progress via XHR).
                await this.send(data.uploadURL, file);

                // 3) Ask Cloudflare (via our server) for the public watch URL.
                let watchUrl = '';
                for (let i = 0; i < 6 && !watchUrl; i++) {
                    const info = await (await fetch(`/app/stream/${data.uid}/info`, {
                        headers: { 'Accept': 'application/json' },
                    })).json();
                    watchUrl = info.watchUrl || '';
                    if (!watchUrl) await new Promise((r) => setTimeout(r, 1500));
                }

                // 4) Write the public watch URL into the target Livewire prop
                //    (link shows even if Cloudflare is still processing).
                await wire.set(this.target, watchUrl);
            } catch (e) {
                this.error = e.message || 'Upload failed.';
            } finally {
                this.uploading = false;
                event.target.value = '';
            }
        },

        /** Upload to this server in chunks; resolves with the video's public URL. */
        async sendLocal(file, csrf) {
            const CHUNK = 2000000;
            const total = Math.max(1, Math.ceil(file.size / CHUNK));
            const uploadId = (window.crypto && window.crypto.randomUUID)
                ? window.crypto.randomUUID()
                : Date.now().toString(36) + '-' + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);

            for (let index = 0; index < total; index++) {
                const form = new FormData();
                form.append('upload_id', uploadId);
                form.append('index', String(index));
                form.append('total', String(total));
                form.append('chunk', file.slice(index * CHUNK, (index + 1) * CHUNK), 'chunk');

                // A phone on the move drops the odd request: retry a chunk a
                // few times before giving up on the whole video.
                let data = null;
                for (let attempt = 0; attempt < 4; attempt++) {
                    try {
                        const res = await fetch('/app/video/upload-chunk', {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                            body: form,
                        });
                        const body = await res.json().catch(() => ({}));
                        if (res.ok) { data = body; break; }
                        // A refusal (not a video, too big) won't change on retry.
                        if (res.status === 422) throw Object.assign(new Error(body.error || 'Upload failed.'), { final: true });
                    } catch (e) {
                        if (e.final) throw e;
                    }
                    await new Promise((r) => setTimeout(r, 1000 * (attempt + 1)));
                }
                if (data === null) throw new Error('Network error during upload. Please try again.');

                this.progress = Math.round(((index + 1) / total) * 100);
                if (index === total - 1) {
                    if (!data.url) throw new Error('Upload failed.');
                    return data.url;
                }
            }
            throw new Error('Upload failed.');
        },

        send(url, file) {
            return new Promise((resolve, reject) => {
                const form = new FormData();
                form.append('file', file);
                const xhr = new XMLHttpRequest();
                xhr.open('POST', url, true);
                xhr.upload.onprogress = (e) => {
                    if (e.lengthComputable) this.progress = Math.round((e.loaded / e.total) * 100);
                };
                xhr.onload = () => (xhr.status >= 200 && xhr.status < 300)
                    ? resolve()
                    : reject(new Error('Upload failed (HTTP ' + xhr.status + '). The file may be over 200 MB.'));
                xhr.onerror = () => reject(new Error('Network error during upload.'));
                xhr.send(form);
            });
        },

        async copy(text) {
            try { await navigator.clipboard.writeText(text); } catch (e) { /* ignore */ }
        },
    }));

    /**
     * "Copy" on the limousine queue: lifts the rendered table as TSV so it
     * pastes straight into Excel or Sheets with the columns intact.
     *
     * Client-side on purpose — it copies exactly the page being looked at, and
     * needs no endpoint. Falls back to execCommand because clipboard.writeText
     * requires a secure context, which a plain-HTTP intranet install may not be.
     */
    window.Alpine.data('limoQueueCopy', () => ({
        copied: false,

        copyTable() {
            copyTableById('limo-queue', () => {
                this.copied = true;
                setTimeout(() => { this.copied = false; }, 2000);
            });
        },
    }));

    /**
     * The same table-lifting copy, generalised for the engine list-view's
     * Export bar — any model's list, not just the booking queue. Takes the
     * table's element id so one Alpine component serves every model's page.
     */
    window.Alpine.data('listExportCopy', () => ({
        copied: false,

        copyTable(tableId) {
            copyTableById(tableId, () => {
                this.copied = true;
                setTimeout(() => { this.copied = false; }, 2000);
            });
        },
    }));

    /**
     * Copy one trip's WhatsApp message. A store rather than component data
     * because every row needs it — this way the fallback lives once instead of
     * being duplicated per row.
     *
     * Same secure-context caveat as the table copy: `clipboard.writeText` is
     * unavailable over plain HTTP, so a hidden textarea + execCommand is kept as
     * the fallback for an intranet install.
     */
    /**
     * A date field that always reads day/month/year.
     *
     * A native <input type="date"> renders in the BROWSER's locale, not the
     * page's — a machine set to US English shows 08/31/2026 for the 31st of
     * August, and no attribute overrides it. Bahrain writes day/month/year, so
     * the display is ours: a text box we format, over the real input we keep.
     *
     * The native input stays in the DOM with its wire:model untouched, holding
     * the ISO value Livewire and the database expect. This only reads it and
     * writes back to it, so binding, validation and storage are unchanged — and
     * the calendar button still opens the browser's own picker.
     */
    window.Alpine.data('dateField', (type, calendar = false, weekdayNames = [], monthNames = []) => ({
        type,
        display: '',
        observer: null,

        // Opt-in month grid. A phone hands a date field to the OS, and the
        // OS wheel never says which weekday a number is — so a dispatcher
        // choosing "the 24th" could not see it was the Thursday they meant.
        calendar,
        weekdayNames,
        monthNames,
        calendarOpen: false,
        viewYear: 0,
        viewMonth: 0,
        time: '',
        // A day or time picked in the open grid that is not written yet. Every
        // write is a round trip that redraws the form, which shut the panel
        // after the hour was picked and before the minute; so the grid holds
        // its choice and writes it once, on Done or on closing.
        pending: false,
        touch: false,
        // Kept in step by sync(), not read off the input each time: a DOM
        // property is not reactive, so the highlighted day and the line
        // naming the weekday would both go stale the moment one was picked.
        chosen: '',

        init(attempt = 0) {
            const native = this.$refs.native;

            // A Livewire redraw that turns another element into this one runs
            // init() before the inputs inside have arrived. Wait for them
            // instead of crashing, or the box never shows a picked date.
            if (!native || !this.$refs.text) {
                if (attempt < 10) this.$nextTick(() => this.init(attempt + 1));
                return;
            }

            // Livewire renders a wire:model input with NO value attribute and
            // fills it AFTER it boots, by ASSIGNING the value property. That
            // fires no `change` and mutates no attribute, so watching the
            // attribute never saw it and init() ran too early to catch it —
            // which is why every server-set date drew an empty box while the
            // component held the right value all along. Wrapping the property
            // setter is what actually catches it, our own write() included.
            const desc = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(native), 'value');
            if (desc && desc.get && desc.set) {
                Object.defineProperty(native, 'value', {
                    configurable: true,
                    enumerable: desc.enumerable,
                    get: () => desc.get.call(native),
                    set: (value) => { desc.set.call(native, value); this.sync(); },
                });
            }

            // A tap must open the grid rather than the phone's keyboard, so the
            // text box goes readonly on a touch screen — and only there, since
            // typing the date is how the desk enters most of them.
            try {
                this.touch = this.calendar && window.matchMedia('(pointer: coarse)').matches;
            } catch (e) {
                this.touch = false;
            }

            this.sync();
            // Belt and braces for the ordering above: if Livewire got there
            // first, the value is already sitting on the input.
            this.$nextTick(() => this.sync());

            // Still watched, for anything that sets the attribute instead.
            this.observer = new MutationObserver(() => this.sync());
            this.observer.observe(native, { attributes: true, attributeFilter: ['value'] });
            native.addEventListener('change', () => this.sync());
        },

        destroy() {
            this.observer?.disconnect();
        },

        get withTime() {
            return this.type === 'datetime-local';
        },

        /** ISO in the input → day/month/year on screen. */
        sync() {
            const raw = (this.$refs.native.value || '').trim();
            if (raw === '') { this.display = ''; this.chosen = ''; return; }

            const parts = raw.split('T');
            const ymd = parts[0].split('-');
            if (ymd.length !== 3) { this.display = ''; this.chosen = ''; return; }

            this.chosen = parts[0];

            const stamp = ymd[2] + '/' + ymd[1] + '/' + ymd[0];
            this.display = this.withTime && parts[1]
                ? stamp + ' ' + parts[1].slice(0, 5)
                : stamp;
        },

        /** What was typed → ISO in the input, or back to what it was. */
        commit() {
            const typed = (this.display || '').trim();

            if (typed === '') {
                this.write('');
                return;
            }

            // Day first, and forgiving about the separator: 31/08/2026,
            // 31-08-2026 and 31.8.26 are the same date to a person.
            //
            // FOUR digits are tried before two, and the order is the whole
            // point: alternation takes the first branch that matches, so
            // `\d{2}` first ate the "20" of "2026" and left the "26" unread.
            // Everything after the year is optional, so the match still
            // succeeded — and every four-digit year a person typed was saved
            // as 20xx, with the time silently dropped. "2026" became 2020, and
            // correcting it by hand appeared to do nothing at all.
            const match = typed.match(/^(\d{1,2})[\/\-. ](\d{1,2})[\/\-. ](\d{4}|\d{2})(?:[ ,]+(\d{1,2}):(\d{2}))?/);
            if (!match) { this.sync(); return; }

            const day = Number(match[1]);
            const month = Number(match[2]);
            const year = match[3].length === 2 ? 2000 + Number(match[3]) : Number(match[3]);

            if (month < 1 || month > 12 || day < 1 || day > 31) { this.sync(); return; }

            const pad = (n) => String(n).padStart(2, '0');
            const iso = year + '-' + pad(month) + '-' + pad(day);

            // Refuses the 31st of a 30-day month rather than rolling it over.
            const probe = new Date(iso + 'T00:00:00');
            if (probe.getDate() !== day || probe.getMonth() + 1 !== month) { this.sync(); return; }

            this.write(this.withTime
                ? iso + 'T' + pad(Number(match[4] ?? 0)) + ':' + (match[5] ?? '00')
                : iso);
        },

        write(value) {
            const native = this.$refs.native;
            native.value = value;
            // The events Livewire listens for on the control it bound to.
            native.dispatchEvent(new Event('input', { bubbles: true }));
            native.dispatchEvent(new Event('change', { bubbles: true }));
            this.sync();
        },

        /** The browser's own calendar, over the input that is really there. */
        pick() {
            const native = this.$refs.native;
            try { native.showPicker(); } catch (e) { native.focus(); }
        },

        // ---- the opt-in month grid ------------------------------------

        get monthLabel() {
            return (this.monthNames[this.viewMonth] || '') + ' ' + this.viewYear;
        },

        /** "Thursday 24 September 2026" — the weekday said in words. */
        get chosenSummary() {
            const iso = this.chosen;
            if (iso === '') return '';

            const parts = iso.split('-').map(Number);
            const date = new Date(parts[0], parts[1] - 1, parts[2]);
            if (Number.isNaN(date.getTime())) return '';

            // The long weekday name is the short one the server sent unless a
            // longer one is available; either way it comes from the server's
            // locale, never the phone's.
            const weekday = this.weekdayNames[date.getDay()] || '';

            return weekday + ' ' + parts[2] + ' ' + (this.monthNames[parts[1] - 1] || '') + ' ' + parts[0];
        },

        toggleCalendar() {
            this.calendarOpen ? this.closeCalendar() : this.openCalendar();
        },

        /**
         * Opens on the month ALREADY chosen — the "scroll to the right date"
         * part. Nothing chosen yet lands on this month, where today is ringed.
         */
        openCalendar() {
            const iso = this.chosen;
            const today = new Date();

            if (iso !== '') {
                const parts = iso.split('-').map(Number);
                this.viewYear = parts[0];
                this.viewMonth = parts[1] - 1;
            } else {
                this.viewYear = today.getFullYear();
                this.viewMonth = today.getMonth();
            }

            this.time = (this.$refs.native.value || '').split('T')[1]?.slice(0, 5) || '';
            this.pending = false;
            this.calendarOpen = true;
        },

        /** Closing by any route keeps what was picked: it is written now. */
        closeCalendar() {
            if (this.pending) {
                this.pending = false;
                if (this.chosen !== '' && this.time !== '') {
                    this.write(this.chosen + 'T' + this.time);
                }
            }
            this.calendarOpen = false;
        },

        /**
         * Done: the same close, but it hands focus back to the field. Closing
         * by clicking elsewhere must NOT do that — there the person has already
         * chosen where they are going next.
         */
        confirmCalendar() {
            this.closeCalendar();
            this.$refs.text?.focus();
        },

        shiftMonth(step) {
            const moved = new Date(this.viewYear, this.viewMonth + step, 1);
            this.viewYear = moved.getFullYear();
            this.viewMonth = moved.getMonth();
        },

        /**
         * The visible month as 7-column rows: leading blanks so the 1st sits
         * under its own weekday, then every day of the month.
         *
         * @returns {Array<number|null>}
         */
        monthGrid() {
            const first = new Date(this.viewYear, this.viewMonth, 1).getDay();
            const days = new Date(this.viewYear, this.viewMonth + 1, 0).getDate();
            const cells = [];

            for (let i = 0; i < first; i++) cells.push(null);
            for (let day = 1; day <= days; day++) cells.push(day);

            return cells;
        },

        iso(day) {
            const pad = (n) => String(n).padStart(2, '0');

            return this.viewYear + '-' + pad(this.viewMonth + 1) + '-' + pad(day);
        },

        isChosen(day) {
            return day !== null && this.iso(day) === this.chosen;
        },

        isToday(day) {
            if (day === null) return false;
            const now = new Date();

            return this.viewYear === now.getFullYear()
                && this.viewMonth === now.getMonth()
                && day === now.getDate();
        },

        choose(day) {
            if (day === null) return;

            if (!this.withTime) {
                this.write(this.iso(day));
                this.closeCalendar();

                return;
            }

            // A booking taken now is usually for soon, so an unset time starts
            // at this moment rather than at midnight — which would be a real
            // time nobody chose, on a desk that genuinely books 00:30 airport runs.
            if (this.time === '') {
                const now = new Date();
                this.time = String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
            }

            // Left OPEN and held, not written: the time still has to be set,
            // and writing now would redraw the form and shut the panel. It is
            // written on Done, Escape, the calendar button or a click elsewhere.
            this.chosen = this.iso(day);
            this.pending = true;
            this.showPending();
        },

        /** The box shows the held choice while the grid is open. */
        showPending() {
            if (this.chosen === '') return;
            const ymd = this.chosen.split('-');
            this.display = ymd[2] + '/' + ymd[1] + '/' + ymd[0] + (this.time !== '' ? ' ' + this.time : '');
        },

        /** The time changed on its own; keep the day that is already chosen. */
        applyTime() {
            if (this.time === '') return;

            const iso = this.chosen;
            if (iso === '') return;

            this.write(iso + 'T' + this.time);
        },

        /*
         * Hour and minute are two plain drop-downs rather than the browser's
         * time box: on a phone that box is a fiddly spinner (and shows AM/PM
         * on some), where a list of 00–23 and one of minutes is one tap each.
         */
        hourPart() {
            return this.time.slice(0, 2);
        },

        minutePart() {
            return this.time.slice(3, 5);
        },

        /** Every 5 minutes, plus a stored minute that falls between them. */
        minuteOptions() {
            const options = [];
            for (let m = 0; m < 60; m += 5) options.push(String(m).padStart(2, '0'));
            const current = this.minutePart();
            if (current !== '' && !options.includes(current)) {
                options.push(current);
                options.sort();
            }

            return options;
        },

        setTimePart(part, value) {
            if (value === '') return;
            const hour = part === 'hour' ? value : (this.hourPart() || '00');
            const minute = part === 'minute' ? value : (this.minutePart() || '00');
            this.time = hour + ':' + minute;
            this.pending = true;
            this.showPending();
        },
    }));

    // Copying, and the trip number that copies a trip's message: ./trip-copy.js.
    window.Alpine.store('clip', clip);
    window.Alpine.store('limoTrip', limoTrip);

    /**
     * A per-row 3-dot actions menu, `fixed` at viewport coords so it escapes
     * a scrollable table's `overflow-x-auto` clip (see the app-bar dropdown's
     * own comment for why `fixed` is needed there at all).
     *
     * A row near the BOTTOM of the screen — on a phone, or a long list on a
     * laptop — used to always open the panel downward regardless of whether
     * it fit, cropping the lower items off-screen where nothing could reach
     * them by touch or by mouse. `toggle()` measures the panel's real height
     * (it varies per row: Edit / payment link / sign status are conditional)
     * on the next tick and flips it to open ABOVE the trigger instead when
     * there isn't room below; `max-h-[70vh] overflow-y-auto` on the panel
     * itself is the last-resort fallback for a panel taller than the screen.
     */
    window.Alpine.data('rowActionsMenu', () => ({
        open: false,
        coords: { top: null, bottom: null, left: 0, right: 0, rtl: false },

        toggle(triggerEl) {
            this.open = ! this.open;
            if (! this.open) return;

            const r = triggerEl.getBoundingClientRect();
            const rtl = document.documentElement.getAttribute('dir') === 'rtl';
            const margin = 8, panelW = 224;
            const maxOff = window.innerWidth - panelW - margin;
            const left = Math.max(margin, Math.min(r.right - panelW, maxOff));
            const right = Math.max(margin, Math.min(window.innerWidth - r.right, maxOff));
            this.coords = { top: r.bottom + 4, bottom: null, left, right, rtl };

            this.$nextTick(() => {
                const panel = this.$refs.panel;
                if (! panel) return;
                // Menus differ in width (w-56, w-64, w-72): re-place it by its
                // real width so a wide one never runs off a phone's edge.
                const w = panel.offsetWidth || panelW;
                const maxW = window.innerWidth - w - margin;
                this.coords = {
                    ...this.coords,
                    left: Math.max(margin, Math.min(r.right - w, maxW)),
                    right: Math.max(margin, Math.min(window.innerWidth - r.right, maxW)),
                };
                if (r.bottom + 4 + panel.offsetHeight > window.innerHeight - margin) {
                    this.coords = { ...this.coords, top: null, bottom: window.innerHeight - r.top + 4 };
                }
            });
        },
    }));

    window.Alpine.data('listColumnPicker', () => ({
        init(el, wire) {
            let dragging = null;

            el.addEventListener('dragstart', (e) => {
                const li = e.target.closest('li[data-col]');
                if (li === null || ! el.contains(li)) return;
                dragging = li;
                li.classList.add('opacity-40');
                // Firefox/Safari refuse to start a drag without setData.
                e.dataTransfer.effectAllowed = 'move';
                try {
                    e.dataTransfer.setData('text/plain', li.dataset.col || '');
                } catch (_) {
                    // IE/Edge legacy quirk swallowed.
                }
            });

            el.addEventListener('dragover', (e) => {
                if (dragging === null) return;
                const li = e.target.closest('li[data-col]');
                if (li === null || li === dragging) return;
                e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                // Insert above when cursor is in upper half of target,
                // else below. Predictable, no flicker.
                const rect = li.getBoundingClientRect();
                const before = (e.clientY - rect.top) < rect.height / 2;
                el.insertBefore(dragging, before ? li : li.nextSibling);
            });

            el.addEventListener('drop', (e) => {
                if (dragging === null) return;
                e.preventDefault();
            });

            el.addEventListener('dragend', () => {
                if (dragging === null) return;
                dragging.classList.remove('opacity-40');
                dragging = null;
                const order = Array.from(el.children)
                    .map((c) => c.getAttribute('data-col'))
                    .filter((v) => v !== null && v !== '');
                // Direct method-call form. $wire.reorderColumns(args)
                // is the Livewire 3 short-hand for $wire.call('reorderColumns', args)
                // and dodges any proxy-chain weirdness around `.call`.
                wire.reorderColumns(order);
            });
        },
    }));

    /**
     * A <select> you can type into.
     *
     * Some of these lists run to hundreds — every customer, every car — and a
     * plain select leaves you scrolling for a name you already know. This puts a
     * search box over the list and filters as you type.
     *
     * It does NOT replace the select. The real control stays in the DOM with its
     * `wire:model` untouched, and this only reads it and writes back to it, so
     * every modifier (.live, .blur, nested keys like `legs.0.car_id`) behaves
     * exactly as before and validation still targets the same field. The picker
     * is an enhancement over a working control, not a replacement for one.
     *
     * The options are read FROM the select rather than passed in a second time,
     * so a Livewire re-render that changes them needs no other channel to say so.
     */
    window.Alpine.data('searchableSelect', (model = '') => ({
        open: false,
        query: '',
        label: '',
        options: [],
        active: 0,
        observer: null,
        model,
        // Set once the person operates the field: from then on the control
        // says what is chosen, including when they choose nothing.
        touched: false,

        init() {
            this.sync();

            // Livewire fills a wire:model control from the component's own
            // state AFTER Alpine has initialised, and it does it by setting
            // `value` — which mutates no attribute, so the observer below
            // never hears it. Without this, a saved record's customer read as
            // "— Select —" until someone opened the list (which re-syncs).
            if (this.model) {
                this.$nextTick(() => this.sync());
                try {
                    this.$wire?.$watch(this.model, () => this.sync());
                } catch (e) {
                    // An older Livewire without $watch: the re-read above and
                    // the observer still cover the ordinary cases.
                }
            }

            // Livewire re-renders patch the option list and the chosen value
            // straight into the DOM without firing `change`, so watch the
            // control itself — otherwise the button goes on showing a name that
            // is no longer selected.
            this.observer = new MutationObserver(() => this.sync());
            this.observer.observe(this.$refs.native, {
                childList: true, subtree: true, attributes: true, characterData: true,
            });

            this.$refs.native.addEventListener('change', () => this.sync());
        },

        destroy() {
            this.observer?.disconnect();
        },

        /** Re-read the native control: its options, and which one is on. */
        sync() {
            const native = this.$refs.native;
            // The picker has left the page (its dialog closed) while Livewire
            // still reports the field it watched: nothing to read any more.
            if (! native) return;

            this.options = Array.from(native.options)
                // The leading blank is the placeholder, offered as "clear"
                // rather than as something to search for.
                .filter((option) => option.value !== '')
                .map((option) => ({ value: option.value, label: option.textContent.trim() }));

            // The CONTROL is the truth, and this never writes to it. It is what
            // Livewire reads, and this runs on `change` — from a listener added
            // before the one wire:model puts on the control, because Alpine
            // initialises this wrapper before the select inside it. Writing here
            // wiped a fresh choice back to the old value before Livewire could
            // read it, so picking a customer on a NEW booking did nothing at all.
            //
            // The component's own state is consulted for one case only: the
            // control still blank and nobody having touched it, which is the
            // moment before Livewire has filled it in (it sets `value`, which
            // mutates no attribute, so nothing else would tell us).
            let value = native.value;
            if (value === '' && ! this.touched && this.model && this.$wire) {
                const state = this.$wire.get(this.model);
                value = state === null || state === undefined ? '' : String(state);
            }

            const chosen = Array.from(native.options).find((option) => option.value === value);
            this.label = chosen && chosen.value !== '' ? chosen.textContent.trim() : '';
        },

        get matches() {
            const query = this.query.trim().toLowerCase();
            if (query === '') return this.options;

            // Every word has to appear somewhere, so "ahmed 973" finds a person
            // by name and number at once without them being typed adjacently.
            const words = query.split(/\s+/);

            // A phone number typed with its country code or spaces is matched
            // on its last 8 digits, so "+962 7 9678 1946" finds "0796781946".
            const digits = query.replace(/\D/g, '').replace(/^0+/, '');
            const phone = /\p{L}/u.test(query) || digits.length < 7 ? null : digits.slice(-8);

            return this.options.filter((option) => {
                const haystack = option.label.toLowerCase();
                if (phone !== null && haystack.replace(/\D/g, '').includes(phone)) return true;

                return words.every((word) => haystack.includes(word));
            });
        },

        show() {
            this.sync();
            this.query = '';
            this.active = 0;
            this.open = true;
            this.$nextTick(() => this.$refs.search?.focus());
        },

        close() {
            this.open = false;
            this.query = '';
        },

        toggle() {
            this.open ? this.close() : this.show();
        },

        /** Write the choice to the real control, and let Livewire hear it. */
        pick(value) {
            const native = this.$refs.native;

            // Before the value is written, because the `change` below re-enters
            // sync() and it must not reach past the control to the old state.
            this.touched = true;
            native.value = value;

            // Livewire is bound to the control, so it listens for the events a
            // person operating one would raise.
            native.dispatchEvent(new Event('input', { bubbles: true }));
            native.dispatchEvent(new Event('change', { bubbles: true }));

            this.sync();
            this.close();
            this.$refs.button?.focus();
        },

        clear() {
            this.pick('');
        },

        move(step) {
            const count = this.matches.length;
            if (count === 0) return;

            this.active = (this.active + step + count) % count;

            this.$nextTick(() => {
                this.$refs.list
                    ?.querySelector('[data-active="true"]')
                    ?.scrollIntoView({ block: 'nearest' });
            });
        },

        choose() {
            const option = this.matches[this.active];
            if (option) this.pick(option.value);
        },
    }));
});
