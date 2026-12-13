/**
 * A screen shown again without the server being asked draws itself again.
 *
 * Back inside the app, Back to a page the browser kept whole, and coming back
 * to the app after a while all put an OLD screen in front of a person. The
 * screens that opt in (data-redraw-on-return) must then ask Livewire for a
 * fresh drawing; this runs the script against a stand-in page and checks
 * exactly when it asks.
 */
import { test, before, beforeEach, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';

const listeners = { document: {}, window: {} };
const page = { hidden: false, screens: [] };
const refreshed = [];

/** One Livewire screen on the page, with `marks` elements that opt in. */
const screen = (id, marks = 1) => Array.from({ length: marks }, () => ({
    closest: () => ({ getAttribute: () => id }),
}));

before(async () => {
    Object.defineProperty(globalThis, 'document', {
        configurable: true,
        writable: true,
        value: {
            get hidden() { return page.hidden; },
            addEventListener: (type, handler) => { listeners.document[type] = handler; },
            querySelectorAll: (selector) => (selector === '[data-redraw-on-return]' ? page.screens : []),
        },
    });
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        writable: true,
        value: {
            addEventListener: (type, handler) => { listeners.window[type] = handler; },
            Livewire: { find: (id) => ({ $refresh: () => refreshed.push(id) }) },
        },
    });

    await import('../../resources/js/redraw-on-return.js');
});

beforeEach(() => {
    mock.timers.enable({ apis: ['Date'] });
    refreshed.length = 0;
    page.hidden = false;
    page.screens = [...screen('bookings'), ...screen('crew-box', 2)];
});
afterEach(() => mock.timers.reset());

const navigate = (detail) => { listeners.document['livewire:navigate']({ detail }); listeners.document['livewire:navigated']({}); };
const away = (ms) => {
    page.hidden = true; listeners.document.visibilitychange();
    mock.timers.tick(ms);
    page.hidden = false; listeners.document.visibilitychange();
};

test('Back inside the app (the screen comes from memory) draws each screen again, once', () => {
    navigate({ history: true, cached: true });

    assert.deepEqual(refreshed, ['bookings', 'crew-box']);
});

test('an ordinary link, or a Back that asked the server, is left alone', () => {
    navigate({ history: false, cached: false });
    navigate({ history: true, cached: false });
    navigate(undefined);

    assert.deepEqual(refreshed, []);
});

test('one Back redraws once: the next ordinary navigation does not', () => {
    navigate({ history: true, cached: true });
    refreshed.length = 0;
    listeners.document['livewire:navigated']({});

    assert.deepEqual(refreshed, []);
});

test('Back to a page the browser kept whole draws it again', () => {
    listeners.window.pageshow({ persisted: false });
    assert.deepEqual(refreshed, []);

    listeners.window.pageshow({ persisted: true });
    assert.deepEqual(refreshed, ['bookings', 'crew-box']);
});

test('coming back after a minute or more draws it again; a glance away does not', () => {
    away(20 * 1000);
    assert.deepEqual(refreshed, []);

    away(60 * 1000);
    assert.deepEqual(refreshed, ['bookings', 'crew-box']);
});

test('a page with no such screen, or with Livewire gone, does nothing and does not throw', () => {
    page.screens = [];
    navigate({ history: true, cached: true });
    assert.deepEqual(refreshed, []);

    page.screens = screen('bookings');
    const livewire = window.Livewire;
    window.Livewire = undefined;
    navigate({ history: true, cached: true });
    window.Livewire = { find: () => { throw new Error('the screen has gone'); } };
    navigate({ history: true, cached: true });
    window.Livewire = livewire;

    assert.deepEqual(refreshed, []);
});
