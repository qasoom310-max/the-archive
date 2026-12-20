/**
 * Pictures added to a form before it is sent (IT Department tasks).
 *
 * Each picture is posted on its own, straight to a controller, as soon as it
 * is chosen: the person sees what is attached before pressing Send, and a
 * failed upload shows on that picture instead of losing the whole form. The
 * form's Send then only hands the picture numbers to Livewire.
 *
 * Phone photos are several MB, so a big picture is made smaller in the browser
 * first: the upload has to work on mobile data and inside the server's upload
 * limit. A screenshot that is small already goes up untouched, so its text
 * stays sharp.
 */

const SMALL_ENOUGH = 900 * 1024;
const UPLOAD_LIMIT = 1900 * 1024;
const PLAIN_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
// Tried in order until the picture fits: longest side in pixels, JPEG quality.
const STEPS = [[2000, 0.85], [1600, 0.75], [1200, 0.7]];

function loadImage(url) {
    return new Promise((resolve, reject) => {
        const img = new Image();
        img.onload = () => resolve(img);
        img.onerror = () => reject(new Error('unreadable'));
        img.src = url;
    });
}

function toJpeg(img, side, quality) {
    const scale = Math.min(1, side / Math.max(img.naturalWidth, img.naturalHeight));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
    canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
    const ctx = canvas.getContext('2d');
    // A see-through PNG would turn black as a JPEG: lay white under it.
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

    return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
}

/** The file to upload: the original when it is small already, else a smaller JPEG. */
export async function shrinkPicture(file) {
    const plain = PLAIN_TYPES.includes(file.type);
    if (plain && file.size <= SMALL_ENOUGH) return file;

    const url = URL.createObjectURL(file);
    try {
        let img;
        try {
            img = await loadImage(url);
        } catch (e) {
            // The browser cannot open it (an iPhone HEIC outside Safari, a broken file).
            if (plain && file.size <= UPLOAD_LIMIT) return file;
            throw new Error('unreadable');
        }
        for (const [side, quality] of STEPS) {
            const blob = await toJpeg(img, side, quality);
            if (blob && blob.size <= UPLOAD_LIMIT) {
                const name = (file.name || 'picture').replace(/\.[^.]+$/, '') + '.jpg';
                return new File([blob], name, { type: 'image/jpeg' });
            }
        }
        throw new Error('too-big');
    } finally {
        URL.revokeObjectURL(url);
    }
}

let nextKey = 0;

/**
 * `x-data="pictureUpload($wire, { url, max, texts })"` on the form.
 * `wire` is closure-captured, never stored on `this`: Alpine's reactive proxy
 * would wrap it and break `$wire` method calls (see listColumnPicker).
 */
export function pictureUpload(wire, config) {
    return {
        items: [],          // { key, id, preview, state: 'uploading' | 'done' | 'error', error }
        sending: false,
        note: '',

        get busy() { return this.items.some((item) => item.state === 'uploading'); },
        get full() { return this.items.length >= config.max; },

        ids() {
            return this.items.filter((item) => item.state === 'done' && item.id !== null).map((item) => item.id);
        },

        pick(event) {
            const files = Array.from(event.target.files || []);
            event.target.value = '';
            this.addAll(files);
        },

        /** A screenshot pasted with Ctrl+V lands here; pasted text is left alone. */
        paste(event) {
            const files = Array.from((event.clipboardData && event.clipboardData.files) || [])
                .filter((file) => file.type.startsWith('image/'));
            if (files.length === 0) return;
            event.preventDefault();
            this.addAll(files);
        },

        addAll(files) {
            this.note = '';
            for (const file of files) {
                if (this.items.length >= config.max) {
                    this.note = config.texts.max;
                    break;
                }
                this.add(file);
            }
        },

        async add(file) {
            const key = ++nextKey;
            this.items.push({ key, id: null, preview: URL.createObjectURL(file), state: 'uploading', error: '' });
            // Always write through the list, so Alpine sees the change.
            const set = (changes) => {
                const item = this.items.find((entry) => entry.key === key);
                if (item) Object.assign(item, changes);
            };

            let ready;
            try {
                if (!file.type.startsWith('image/')) throw new Error('not-a-picture');
                ready = await shrinkPicture(file);
            } catch (e) {
                set({ state: 'error', error: e.message === 'too-big' ? config.texts.tooBig : config.texts.unreadable });
                return;
            }

            const data = new FormData();
            data.append('file', ready, ready.name || 'picture.jpg');
            try {
                const response = await fetch(config.url, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                        'Accept': 'application/json',
                    },
                    body: data,
                    credentials: 'same-origin',
                });
                const reply = await response.json().catch(() => ({}));
                if (!response.ok || !reply.id) {
                    set({ state: 'error', error: (reply.errors && reply.errors.file && reply.errors.file[0]) || config.texts.failed });
                    return;
                }
                set({ state: 'done', id: reply.id });
            } catch (e) {
                set({ state: 'error', error: config.texts.failed });
            }
        },

        remove(key) {
            const item = this.items.find((entry) => entry.key === key);
            if (item) URL.revokeObjectURL(item.preview);
            this.items = this.items.filter((entry) => entry.key !== key);
            this.note = '';
        },

        reset() {
            this.items.forEach((item) => URL.revokeObjectURL(item.preview));
            this.items = [];
            this.note = '';
        },

        /** Send the form: calls the Livewire action with the numbers of the pictures that went up. */
        async submit(method) {
            if (this.busy || this.sending) return;
            this.sending = true;
            try {
                await wire.call(method, this.ids());
            } finally {
                this.sending = false;
            }
        },
    };
}
