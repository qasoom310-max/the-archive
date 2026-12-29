/**
 * The driver page's camera: which lens it opens, that it asks for no zoom, and
 * that the photo it keeps is sideways however the phone is held.
 *
 * A real camera cannot be tested here; what the script decides from what the
 * browser tells it can.
 *
 * Run: node --test tests/js/   (PHPUnit runs it too: PageScriptTest).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { pickBackCamera, landscapeCrop, constraints, unzoom, open, capture } from '../../resources/js/driver-camera.js';

const cam = (deviceId, label) => ({ kind: 'videoinput', deviceId, label });

test('an Android phone opens lens 0, not the zoom lens', () => {
    const devices = [
        cam('tele', 'camera2 2, facing back'),
        cam('front', 'camera2 1, facing front'),
        cam('main', 'camera2 0, facing back'),
        { kind: 'audioinput', deviceId: 'mic', label: 'Default' },
    ];
    assert.equal(pickBackCamera(devices), 'main');
});

test('an iPhone opens "Back Camera", not the dual, ultra wide or telephoto one', () => {
    const devices = [
        cam('dual', 'Back Dual Wide Camera'),
        cam('ultra', 'Back Ultra Wide Camera'),
        cam('tele', 'Back Telephoto Camera'),
        cam('wide', 'Back Camera'),
        cam('front', 'Front Camera'),
    ];
    assert.equal(pickBackCamera(devices), 'wide');
});

test('no names (permission not given yet) chooses nothing', () => {
    assert.equal(pickBackCamera([cam('a', ''), cam('b', '')]), null);
    assert.equal(pickBackCamera([]), null);
});

test('an upright frame keeps a sideways 4:3 band across the middle', () => {
    assert.deepEqual(landscapeCrop(1080, 1920), { sx: 0, sy: 555, sw: 1080, sh: 810 });
});

test('a sideways 16:9 frame loses a little at the sides only', () => {
    assert.deepEqual(landscapeCrop(1920, 1080), { sx: 240, sy: 0, sw: 1440, sh: 1080 });
});

test('a 4:3 frame is kept whole', () => {
    assert.deepEqual(landscapeCrop(1920, 1440), { sx: 0, sy: 0, sw: 1920, sh: 1440 });
});

test('the camera is asked for a 4:3 picture, by lens when one is chosen', () => {
    const plain = constraints(null).video;
    assert.deepEqual(plain.facingMode, { ideal: 'environment' });
    assert.equal(plain.width.ideal / plain.height.ideal, 4 / 3);
    assert.deepEqual(constraints('main').video.deviceId, { exact: 'main' });
});

function stream(deviceId, zoom) {
    const applied = [];
    const track = {
        stopped: false,
        stop() { this.stopped = true; },
        getSettings: () => ({ deviceId }),
        getCapabilities: () => (zoom ? { zoom } : {}),
        applyConstraints: async (c) => { applied.push(c); },
    };
    return { applied, track, getVideoTracks: () => [track], getTracks: () => [track] };
}

test('the lens is set to 1x when the browser allows zoom', async () => {
    const s = stream('main', { min: 1, max: 10 });
    await unzoom(s);
    assert.deepEqual(s.applied, [{ advanced: [{ zoom: 1 }] }]);
});

test('a lens that cannot go below 2x is set to its widest', async () => {
    const s = stream('main', { min: 2, max: 10 });
    await unzoom(s);
    assert.deepEqual(s.applied, [{ advanced: [{ zoom: 2 }] }]);
});

test('no zoom control (iPhone Safari) changes nothing', async () => {
    const s = stream('main', null);
    await unzoom(s);
    assert.deepEqual(s.applied, []);
});

test('when the phone opens its zoom lens first, it is closed and lens 0 is opened', async () => {
    const first = stream('tele', null);
    const second = stream('main', { min: 1, max: 8 });
    const asked = [];
    const media = {
        getUserMedia: async (c) => { asked.push(c); return asked.length === 1 ? first : second; },
        enumerateDevices: async () => [cam('tele', 'camera2 2, facing back'), cam('main', 'camera2 0, facing back')],
    };

    const s = await open(media);

    assert.equal(s, second);
    assert.equal(first.track.stopped, true, 'the first lens is closed before the next opens');
    assert.deepEqual(asked[1].video.deviceId, { exact: 'main' });
    assert.deepEqual(second.applied, [{ advanced: [{ zoom: 1 }] }]);
});

test('when the main lens will not open, the default one is opened again', async () => {
    const first = stream('tele', null);
    const again = stream('tele', null);
    let calls = 0;
    const media = {
        getUserMedia: async () => {
            calls++;
            if (calls === 2) throw new Error('NotReadableError');
            return calls === 1 ? first : again;
        },
        enumerateDevices: async () => [cam('tele', 'camera2 2, facing back'), cam('main', 'camera2 0, facing back')],
    };

    assert.equal(await open(media), again);
});

test('the photo is drawn from the middle band of an upright frame', () => {
    const draws = [];
    const doc = {
        createElement: () => ({ width: 0, height: 0, getContext: () => ({ drawImage: (...a) => draws.push(a) }) }),
    };
    const video = { videoWidth: 1080, videoHeight: 1920 };

    const canvas = capture(video, doc);

    assert.equal(canvas.width, 1080);
    assert.equal(canvas.height, 810);
    assert.deepEqual(draws[0].slice(1), [0, 555, 1080, 810, 0, 0, 1080, 810]);
    assert.equal(capture({ videoWidth: 0, videoHeight: 0 }, doc), null);
});
