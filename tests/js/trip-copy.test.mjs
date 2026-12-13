/**
 * The trip-number press, run against a stand-in browser.
 *
 * What a real browser decides (whether a tap may write to the clipboard) cannot
 * be tested here. What the page's own script does with the answer can: it asks
 * the server on every press, copies only what the server answered, and says
 * "copied" only when the clipboard really took it.
 *
 * Run: node --test tests/js/   (PHPUnit runs it too: PageScriptTest).
 */
import { test, beforeEach, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';
import { clip, limoTrip } from '../../resources/js/trip-copy.js';

const SHORT = '*Ref. # 20501*\n🚗 Trip: https://erp.test/d/abc\n🧾 Bills: https://erp.test/b/abcd';
const FULL = '*Ref. # 20501*\nPick up: Demo Tower';

/** Everything the script touches in a browser, with the clipboard's mood set per test. */
function browser({ write = 'takes', writeText = 'takes', oldWay = false, secure = true } = {}) {
    const clipboard = { held: null, writes: 0 };
    const refuse = () => Promise.reject(new Error('NotAllowedError'));

    const navigator = {
        clipboard: {
            // The modern call: handed a promise of the text inside the tap.
            write: async (items) => {
                clipboard.writes++;
                const text = await (await items[0].parts['text/plain']).text();
                if (write !== 'takes') return refuse();
                clipboard.held = text;
            },
            writeText: async (text) => {
                clipboard.writes++;
                if (writeText !== 'takes') return refuse();
                clipboard.held = text;
            },
        },
    };
    const area = { style: {}, select() {}, value: '' };
    const document = {
        body: { appendChild() {}, removeChild() {} },
        createElement: () => area,
        execCommand: () => { if (oldWay) clipboard.held = area.value; return oldWay; },
    };
    const window = {
        isSecureContext: secure,
        ClipboardItem: class { constructor(parts) { this.parts = parts; } },
        location: { reloads: 0, reload() { this.reloads++; } },
    };

    Object.defineProperty(globalThis, 'navigator', { value: navigator, configurable: true, writable: true });
    Object.defineProperty(globalThis, 'document', { value: document, configurable: true, writable: true });
    Object.defineProperty(globalThis, 'window', { value: window, configurable: true, writable: true });

    return { clipboard, window };
}

/** The server: answers in turn, and remembers what it was asked. */
function server(...answers) {
    const asked = [];
    globalThis.fetch = (url, options) => {
        asked.push({ url, options });
        const answer = answers.length > 1 ? answers.shift() : answers[0];
        if (answer instanceof Error) return Promise.reject(answer);

        return Promise.resolve({
            ok: answer.status === undefined || answer.status === 200,
            status: answer.status ?? 200,
            json: async () => answer.body,
        });
    };

    return asked;
}

const answer = (text, kind, version = 'v1') => ({ body: { text, kind, version } });
const button = (version = 'v1') => ({ dataset: { copyUrl: '/app/limousine/trip/7/copy-text?ws=0', copyVersion: version } });
const fresh = () => ({ done: false, failed: false, busy: false, kind: '' });
const screen = () => ({ refreshed: 0, $refresh() { this.refreshed++; } });

/** Let every promise in the press settle (timers are held still). */
const settle = async () => { for (let i = 0; i < 25; i++) await new Promise((done) => setImmediate(done)); };

beforeEach(() => mock.timers.enable({ apis: ['setTimeout', 'Date'] }));
afterEach(() => mock.timers.reset());

test('a press asks the server, there and then, and copies its answer', async () => {
    const { clipboard } = browser();
    const asked = server(answer(SHORT, 'driver'));
    const el = button(); const state = fresh(); const wire = screen();

    limoTrip.press(el, state, wire);
    assert.equal(state.busy, true);
    await settle();

    assert.equal(asked.length, 1);
    assert.equal(asked[0].url, '/app/limousine/trip/7/copy-text?ws=0');
    assert.equal(asked[0].options.cache, 'no-store');
    assert.equal(clipboard.held, SHORT);
    assert.deepEqual({ ...state }, { done: true, failed: false, busy: false, kind: 'driver' });
    assert.equal(wire.refreshed, 0, 'a page that is up to date is left alone');
});

test('every press asks again: nothing from the last press is reused', async () => {
    const { clipboard } = browser();
    const asked = server(answer(FULL, 'full'), answer(SHORT, 'driver', 'v2'));
    const el = button(); const state = fresh(); const wire = screen();

    limoTrip.press(el, state, wire);
    await settle();
    assert.equal(clipboard.held, FULL);
    assert.equal(state.kind, 'full');

    // Somebody names the driver; the same old button is pressed again.
    mock.timers.tick(5000);
    limoTrip.press(el, state, wire);
    await settle();

    assert.equal(asked.length, 2);
    assert.equal(clipboard.held, SHORT);
    assert.equal(state.kind, 'driver');
    assert.equal(wire.refreshed, 1, 'the page learns it is behind the trip and draws itself again');
});

test('it says which message went out', async () => {
    browser();
    server(answer(FULL, 'full'));
    const state = fresh();

    limoTrip.press(button(), state, screen());
    await settle();

    assert.deepEqual({ done: state.done, kind: state.kind }, { done: true, kind: 'full' });
});

test('the label goes away by itself, the "no driver linked" one later', async () => {
    browser();
    server(answer(SHORT, 'driver'));
    const state = fresh();
    limoTrip.press(button(), state, screen());
    await settle();
    mock.timers.tick(1499); assert.equal(state.done, true);
    mock.timers.tick(2); assert.equal(state.done, false);

    server(answer(FULL, 'full'));
    limoTrip.press(button(), state, screen());
    await settle();
    mock.timers.tick(2900); assert.equal(state.done, true);
    mock.timers.tick(200); assert.equal(state.done, false);
});

test('with no connection nothing is copied and the button says so', async () => {
    const { clipboard } = browser();
    const asked = server(new TypeError('Failed to fetch'));
    const el = button(); const state = fresh(); const wire = screen();

    limoTrip.press(el, state, wire);
    await settle();

    assert.equal(clipboard.held, null, 'there is no old message to fall back on');
    assert.deepEqual({ ...state }, { done: false, failed: true, busy: false, kind: '' });
    assert.equal(wire.refreshed, 0);

    // Press again: it asks again (nothing was kept, there was no answer).
    limoTrip.press(el, state, wire);
    await settle();
    assert.equal(asked.length, 2);
});

test('a clipboard that refuses is "Not copied", never "Copied"', async () => {
    const { clipboard } = browser({ write: 'refuses', writeText: 'refuses', oldWay: false });
    server(answer(SHORT, 'driver'));
    const state = fresh();

    limoTrip.press(button(), state, screen());
    await settle();

    assert.equal(clipboard.held, null);
    assert.deepEqual({ done: state.done, failed: state.failed, busy: state.busy }, { done: false, failed: true, busy: false });
});

test('the answer a browser would not take is copied at once on the next press', async () => {
    // A browser that will not wait for an answer inside a tap, but takes text in hand.
    const { clipboard } = browser({ write: 'refuses', writeText: 'refuses' });
    const asked = server(answer(SHORT, 'driver'));
    const el = button(); const state = fresh();

    limoTrip.press(el, state, screen());
    await settle();
    assert.equal(state.failed, true);

    browser({ write: 'refuses', writeText: 'takes' });
    limoTrip.press(el, state, screen());
    await settle();

    assert.equal(asked.length, 1, 'copied from the answer kept a moment ago, inside the tap');
    assert.equal(state.done, true);
    assert.equal(state.kind, 'driver');

    // And it is not kept for ever: half a minute, then the server is asked again.
    const later = browser({ write: 'refuses', writeText: 'refuses' });
    limoTrip.press(el, state, screen());
    await settle();
    assert.equal(asked.length, 2);
    mock.timers.tick(31000);
    browser();
    limoTrip.press(el, state, screen());
    await settle();
    assert.equal(asked.length, 3, 'an answer older than half a minute is not trusted');
    assert.equal(later.clipboard.held, null);
});

test('a browser with only the old way still copies', async () => {
    const { clipboard } = browser({ secure: false, oldWay: true });
    server(answer(SHORT, 'driver'));
    const state = fresh();

    limoTrip.press(button(), state, screen());
    await settle();

    assert.equal(clipboard.held, SHORT);
    assert.equal(state.done, true);
});

test('a trip held back gives nothing, and the page draws itself again', async () => {
    const { clipboard } = browser();
    server(answer('', ''));
    const state = fresh(); const wire = screen();

    limoTrip.press(button(), state, wire);
    await settle();

    assert.equal(clipboard.held, null);
    assert.equal(state.failed, true);
    assert.equal(wire.refreshed, 1);
});

test('a deleted trip or a lost permission redraws the page; a lost sign-in or another database reloads it', async () => {
    for (const [status, refreshed, reloads] of [[404, 1, 0], [403, 1, 0], [401, 0, 1], [409, 0, 1], [419, 0, 1], [500, 0, 0]]) {
        const { clipboard, window } = browser();
        server({ status, body: {} });
        const state = fresh(); const wire = screen();

        limoTrip.press(button(), state, wire);
        await settle();

        assert.equal(clipboard.held, null, 'HTTP ' + status);
        assert.equal(state.failed, true, 'HTTP ' + status);
        assert.equal(wire.refreshed, refreshed, 'HTTP ' + status + ' redraw');
        assert.equal(window.location.reloads, reloads, 'HTTP ' + status + ' reload');
    }
});

test('a second tap while the first is still asking does nothing', async () => {
    browser();
    const asked = server(answer(SHORT, 'driver'));
    const el = button(); const state = fresh();

    limoTrip.press(el, state, screen());
    limoTrip.press(el, state, screen());
    await settle();

    assert.equal(asked.length, 1);
});

test('the plain copy used by other buttons still copies text in hand', async () => {
    const { clipboard } = browser();
    assert.equal(await clip.copyNow('hello'), true);
    assert.equal(clipboard.held, 'hello');
    assert.equal(await clip.copyNow(''), false);
});
