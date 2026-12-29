/**
 * The driver page's camera (driver-trip.blade.php): opens the MAIN back lens,
 * with no zoom, and gives a sideways (landscape) picture however the phone is
 * held.
 *
 * Why this exists (the owner, 2026-12-29): on Android phones with several back
 * lenses the camera opened about 3x zoomed in. The page asked for a 16:9
 * picture, and a phone may answer that with the telephoto lens or by cropping
 * its 4:3 main sensor. On an iPhone held upright the photo came out upright.
 *
 * Kept apart from the page so the choices can be tested in Node with no browser
 * (tests/js/driver-camera.test.mjs). The page loads it through Vite and finds it
 * on `window.driverCamera`; if it is missing the page falls back to its old call.
 */

/** Width ÷ height of the photo we keep: 4:3, the shape of a phone's main sensor. */
export const PHOTO_ASPECT = 4 / 3;

/** Lenses that are never the one to read a dashboard with. */
const NOT_MAIN = /ultra|tele|macro|depth|infrared|\bir\b|dual|triple/i;

/** A back-facing camera, by the label browsers give it (Android and iPhone). */
const BACK = /back|rear|environment/i;

/**
 * The main back lens out of `enumerateDevices()`, or null when it cannot be told
 * (no labels, or no back camera named). iPhone names it "Back Camera"; Android
 * Chrome names lenses "camera2 0, facing back", "camera2 2, facing back"…, where
 * the lowest number is the main one.
 *
 * @param {Array<{kind: string, label: string, deviceId: string}>} devices
 * @returns {string|null} the deviceId
 */
export function pickBackCamera(devices) {
    const back = (devices || []).filter((d) => d && d.kind === 'videoinput' && BACK.test(d.label || ''));
    if (back.length === 0) return null;

    const exact = back.find((d) => /^back camera$/i.test((d.label || '').trim()));
    if (exact) return exact.deviceId;

    const plain = back.filter((d) => !NOT_MAIN.test(d.label || ''));
    const pool = plain.length > 0 ? plain : back;
    const number = (d) => {
        // The LAST number: "camera2 0, facing back" is lens 0, not 2.
        const m = (d.label || '').match(/(\d+)(?!.*\d)/);
        return m ? parseInt(m[1], 10) : Number.MAX_SAFE_INTEGER;
    };

    return pool.slice().sort((a, b) => number(a) - number(b))[0].deviceId;
}

/**
 * The part of a video frame to keep: the middle, cut to a 4:3 landscape shape.
 * A sideways frame loses a little at the sides; an upright one (an iPhone held
 * upright) keeps a band across the middle, which is where the clocks are when
 * the phone is aimed at them.
 *
 * @returns {{sx: number, sy: number, sw: number, sh: number}}
 */
export function landscapeCrop(width, height) {
    if (!(width > 0) || !(height > 0)) return { sx: 0, sy: 0, sw: 0, sh: 0 };

    let sw = width;
    let sh = Math.round(width / PHOTO_ASPECT);
    if (sh > height) {
        sh = height;
        sw = Math.round(height * PHOTO_ASPECT);
    }

    return { sx: Math.round((width - sw) / 2), sy: Math.round((height - sh) / 2), sw, sh };
}

/** What we ask the camera for: a 4:3 picture, so the main sensor is not cropped. */
export function constraints(deviceId) {
    const video = { width: { ideal: 1920 }, height: { ideal: 1440 } };
    if (deviceId) {
        video.deviceId = { exact: deviceId };
    } else {
        video.facingMode = { ideal: 'environment' };
    }

    return { video, audio: false };
}

/** Set the lens to 1x where the browser lets us (Chrome on Android does). */
export async function unzoom(stream) {
    const track = stream && stream.getVideoTracks ? stream.getVideoTracks()[0] : null;
    if (!track || typeof track.getCapabilities !== 'function') return;

    const zoom = (track.getCapabilities() || {}).zoom;
    if (!zoom || typeof zoom.min !== 'number') return;

    const target = Math.min(Math.max(1, zoom.min), typeof zoom.max === 'number' ? zoom.max : 1);
    try {
        await track.applyConstraints({ advanced: [{ zoom: target }] });
    } catch (e) {
        // The browser refused; the picture just stays as it opened.
    }
}

/**
 * Open the main back camera with no zoom. Opens the default back camera first
 * (that is what asks the driver for permission and makes the lens names
 * readable), then moves to the main lens when the default was another one.
 *
 * @param {MediaDevices} media navigator.mediaDevices
 * @returns {Promise<MediaStream>}
 */
export async function open(media) {
    let stream = await media.getUserMedia(constraints(null));

    let main = null;
    let now = null;
    try {
        main = pickBackCamera(await media.enumerateDevices());
        const track = stream.getVideoTracks()[0];
        now = track && track.getSettings ? track.getSettings().deviceId : null;
    } catch (e) {
        // Could not read the lenses: keep the one that opened.
    }

    if (main && now && main !== now) {
        // Close the first one before opening the next: many Android phones
        // cannot have two back lenses open at once.
        stream.getTracks().forEach((t) => t.stop());
        try {
            stream = await media.getUserMedia(constraints(main));
        } catch (e) {
            stream = await media.getUserMedia(constraints(null));
        }
    }

    await unzoom(stream);

    return stream;
}

/**
 * Draw the kept part of the video onto a new canvas. `doc` is `document`.
 *
 * @returns {HTMLCanvasElement|null}
 */
export function capture(video, doc) {
    const crop = landscapeCrop(video.videoWidth, video.videoHeight);
    if (crop.sw === 0) return null;

    const canvas = doc.createElement('canvas');
    canvas.width = crop.sw;
    canvas.height = crop.sh;
    canvas.getContext('2d').drawImage(video, crop.sx, crop.sy, crop.sw, crop.sh, 0, 0, crop.sw, crop.sh);

    return canvas;
}

export const driverCamera = { open, capture, pickBackCamera, landscapeCrop, constraints, unzoom };

if (typeof window !== 'undefined') {
    window.driverCamera = driverCamera;
}
