import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../public/tracks.js', import.meta.url), 'utf8')
    .replace(/^import .*\n/, '');

function appFor(config = {}, globals = {}) {
    let definition;
    runInNewContext(script, {
        URL,
        window: {
            tracks: { photos: null, maxPhotos: 20, photoTypes: { 'image/png': 'PNG', 'image/jpeg': 'JPEG' }, ...config },
            location: { origin: 'https://example.test' },
        },
        createApp(options) {
            definition = options;
            return { mount() {} };
        },
        ...globals,
    });
    const app = Object.assign(definition.data(), definition.methods);
    for (const [name, getter] of Object.entries(definition.computed)) {
        Object.defineProperty(app, name, { get: () => getter.call(app) });
    }
    return app;
}

test('file signatures drive validation, with helpful errors and the 20-photo cap', async () => {
    const file = (name, bytes) => Object.assign(new Blob([Uint8Array.from(bytes)]), { name });
    const valid = file('renamed.txt', [137, 80, 78, 71, 13, 10, 26, 10]);
    const fake = file('fake.jpg', [72, 105]);
    const app = appFor();
    await app.add([fake, ...Array(21).fill(valid)]);
    assert.equal(app.files.length, 20);
    assert.equal(app.files[0].name, 'renamed.txt');
    assert.match(app.message, /fake\.jpg/);
    assert.match(app.message, /up to 20/);
});

test('Replay orders by UTC, omits missing time, and stops at the last photo', () => {
    const first = { index: 1, capturedAt: '2026-06-12T20:00:00Z', lat: 1, lng: 2 };
    const last = { index: 0, capturedAt: '2026-06-12T20:00:00.125000Z', lat: 2, lng: 3 };
    const undated = { index: 2, capturedAt: null, lat: 3, lng: 4 };
    let tick;
    const app = appFor({ photos: [last, undated, first] }, {
        setInterval(callback) { tick = callback; return 1; },
        clearInterval() {},
    });
    assert.equal(app.stopCount, 2);
    app.toggleReplay();
    assert.equal(app.replayPhoto, first);
    tick();
    assert.equal(app.replayPhoto, last);
    assert.equal(app.playing, false);
    app.stepReplay(-1);
    assert.equal(app.replayPhoto, first);
    app.endReplay();
    assert.equal(app.replayPhoto, null);
});

test('Google denial keeps local labels and remote locations retain coordinates', async () => {
    const photo = { index: 0, lat: 40.6892, lng: -74.0445, localPlace: 'Near Battery Park City, NY USA' };
    const geocoder = class { async geocode() { throw new Error('REQUEST_DENIED'); } };
    const app = appFor({ photos: [photo] }, {
        google: { maps: { async importLibrary() { return { Geocoder: geocoder }; } } },
    });
    await app.loadPlaceNames();
    assert.match(app.placeMessage, /REQUEST_DENIED/);
    assert.equal(app.photoLocation(photo), photo.localPlace);
    assert.equal(app.photoLocation({ lat: 0, lng: 0 }), '0.0000, 0.0000');
    assert.equal(app.photoComment({}), 'No comment');
});

test('Copy URL uses the current origin and shows the check mark only on success', async () => {
    let value, reset, selected = false;
    const clipboard = { async writeText(url) { value = url; } };
    const app = appFor({ sharePath: '/trails/A1b2c3' }, {
        navigator: { clipboard },
        document: { getElementById: () => ({ select() { selected = true; } }) },
        setTimeout(callback) { reset = callback; return 1; },
        clearTimeout() {},
    });
    await app.share();
    assert.equal(value, 'https://example.test/trails/A1b2c3');
    assert.equal(app.copied, true);
    reset();
    assert.equal(app.copied, false);
    clipboard.writeText = async () => { throw new Error('Clipboard unavailable'); };
    await app.share();
    assert.equal(app.copied, false);
    assert.equal(selected, true);
});

test('guest expiry counts down to the deadline and updates an open tab', () => {
    const epoch = 1800000000000;
    let now = epoch;
    let tick, wait;
    class Clock extends Date { static now() { return now; } }
    const app = appFor({ expiresAt: epoch / 1000 + 72 * 3600 }, {
        Date: Clock, clearTimeout() {}, clearInterval() {},
        setTimeout(cb, ms) { tick = cb; wait = ms; return 1; },
    });
    app.refreshExpiry();
    assert.equal(app.expiryText, 'in 3 days');
    assert.ok(app.expiryTitle);
    const end = app.expiryMs;
    for (const [remaining, label] of [[2 * 3600000, 'in 2 hours'], [120000, 'in 2 minutes'], [1, 'in less than a minute']]) {
        now = end - remaining;
        tick();
        assert.equal(app.expiryText, label);
        assert.equal(app.expired, false);
    }
    assert.equal(wait, 1);
    now = end;
    tick();
    assert.equal(app.expired, true);
    assert.equal(app.expiryText, 'Expired');
    assert.equal(appFor().expired, false);
});

test('map popup opens the gallery on its own photo', () => {
    function element(tag) {
        return { tag, children: [], classList: { add() {} }, append(...nodes) { this.children.push(...nodes); },
            addEventListener(event, listener) { this[event] = listener; }, setAttribute(name, value) { this[name] = value; } };
    }
    let opened;
    const globals = { URL, window: { tracks: { photos: null } }, createApp: () => ({ mount() {} }),
        openGallery(photo, button) { opened = [photo, button]; }, document: { createElement: element } };
    const popup = runInNewContext(script + '\nphotoPopup({name:"night.jpg", url:"/original", mapPreviewUrl:"/preview", comment:"<b>snow</b>"}, openGallery)', globals);
    const [button, caption] = popup.children;
    assert.equal(button.tag, 'button');
    assert.equal(button.children[0].src, '/preview');
    assert.equal(caption.children[2].textContent, '<b>snow</b>');
    button.click();
    assert.equal(opened[0].url, '/original');
    assert.equal(opened[1], button);
});

test('gallery includes every photo in sidebar order, handles sparse IDs and restores focus', () => {
    const photos = [
        {index: 8, name: 'No GPS', lat: null, lng: null},
        {index: 3, name: 'Undated', lat: 1, lng: 2},
        {index: 6, name: 'Dated', lat: 1, lng: 2, capturedAt: '2026-01-01T00:00:00Z'},
    ];
    const app = appFor({photos}, {clearInterval() {}});
    let open = false, focus = false;
    app.$refs = {gallery: {showModal() {open = true;}, close() {open = false; app.galleryClosed();}, querySelector() {return null;}}};
    app.$nextTick = fn => fn();
    assert.equal(app.galleryPhoto, null);
    app.openGallery(photos[1], {isConnected: true, focus() {focus = true;}});
    assert.equal(open, true);
    assert.equal(app.galleryIndex, 1);
    assert.equal(app.galleryPhoto.index, 3);
    app.stepGallery(-1);
    app.stepGallery(-1);
    assert.equal(app.galleryPhoto.index, 6);
    app.selectGallery(2);
    app.stepGallery(1);
    assert.equal(app.galleryPhoto.index, 8);
    app.galleryTouchStart({touches: [{clientX: 10, clientY: 0}]});
    app.galleryTouchEnd({changedTouches: [{clientX: 120, clientY: 2}]});
    assert.equal(app.galleryPhoto.index, 3);
    app.closeGallery();
    assert.equal(app.galleryPhoto, null);
    assert.equal(open, false);
    assert.equal(focus, true);
});

test('appended photos are placed by capture time while photo IDs stay stable', () => {
    const photo = (index, capturedAt, lat = 1) => ({index, capturedAt, lat, lng: lat});
    const photos = [
        photo(0, '2026-06-25T00:00:00Z'),
        photo(1, '2026-06-20T00:00:00Z', null),
        photo(4, '2026-06-01T00:00:00Z'),
        photo(5, '2026-06-02T00:00:00Z', null),
        photo(6, '2026-06-10T00:00:00Z'),
    ];
    const app = appFor({photos});
    assert.equal(app.stopCount, 3);
    assert.deepEqual(Array.from(app.groups[0].photos, p => [p.index, p.stop]), [[4, 1], [6, 2], [0, 3]]);
    assert.deepEqual(Array.from(app.galleryPhotos, p => p.index), [4, 6, 0, 5, 1]);
});
