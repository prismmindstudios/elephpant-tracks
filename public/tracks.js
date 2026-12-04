import { createApp } from './vendor/vue-3.5.47/vue.esm-browser.prod.js';

const config = window.tracks;
const photos = config.photos;
const located = photos?.filter(photo => photo.lat !== null && photo.lng !== null) ?? [];
const sortableTime = ({ capturedAt }) => capturedAt.includes('.') ? capturedAt : capturedAt.replace(/Z$/, '.000000Z');
const orderedByCapture = photos?.filter(photo => photo.capturedAt)
    .sort((a, b) => sortableTime(a).localeCompare(sortableTime(b)) || a.index - b.index) ?? [];
const ordered = orderedByCapture.filter(photo => photo.lat !== null && photo.lng !== null);
ordered.forEach((photo, index) => { photo.stop = index + 1; });

let map;
let info;
let routeLine;
let replayTimer;
let copyTimer;
let expiryTimer;
const markers = new Map();
const positionOf = ({ lat, lng }) => ({ lat, lng });
const locationKey = ({ lat, lng }) => lat + ',' + lng;
const hasComment = photo => Boolean(photo.comment?.trim());
const photoComment = photo => hasComment(photo) ? photo.comment.trim() : 'No comment';
const photoName = photo => photo.name.replace(/^(.+)\.[^.]+$/, '$1');
const photoType = photo => config.photoTypes[photo.mime] ?? '';
const browserZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
const exactTime = new Intl.DateTimeFormat('en', {
    timeZone: browserZone, year: 'numeric', month: 'short', day: 'numeric',
    hour: 'numeric', minute: '2-digit', second: '2-digit', timeZoneName: 'short',
});
const relativeTime = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

async function imageMime(file) {
    const bytes = new Uint8Array(await file.slice(0, 16).arrayBuffer());
    const matches = (offset, signature) => signature.every((byte, index) => bytes[offset + index] === byte);
    if (matches(0, [0xff, 0xd8, 0xff])) return 'image/jpeg';
    if (matches(0, [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a])) return 'image/png';
    if (matches(0, [0x52, 0x49, 0x46, 0x46]) && matches(8, [0x57, 0x45, 0x42, 0x50])) return 'image/webp';
    return null;
}

function placeName(results) {
    const components = results.flatMap(result => result.address_components ?? []);
    const component = type => components.find(part => part.types.includes(type));
    const city = component('locality') ?? component('postal_town') ?? component('administrative_area_level_3');
    const region = component('administrative_area_level_1');
    const country = component('country');
    if (!country || (!city && !region)) return null;

    const countryName = country.short_name === 'US' ? 'USA' : country.long_name;
    if (!city) return region.long_name + ', ' + countryName;
    const regionName = country.short_name === 'US' ? region?.short_name :
        (region?.long_name === city.long_name ? '' : region?.long_name);
    return city.long_name + (regionName ? ', ' + regionName : '') + ' ' + countryName;
}

function geocodingStatus(error) {
    const statuses = /\b(REQUEST_DENIED|OVER_QUERY_LIMIT|ZERO_RESULTS|INVALID_REQUEST|UNKNOWN_ERROR|ERROR)\b/;
    return [error?.code, error?.status, error?.message, error]
        .map(value => typeof value === 'string' ? value.match(statuses)?.[1] : null)
        .find(Boolean) ?? 'ERROR';
}

function photoTimeTitle(photo) {
    const date = new Date(photo.capturedAt ?? '');
    if (Number.isFinite(date.getTime())) {
        const inferred = photo.timeSource === 'location_inferred' ? ' · capture zone inferred: ' + photo.timeZone : '';
        return exactTime.format(date) + ' · ' + photo.capturedAt + inferred;
    }
    if (photo.timeIssue === 'ambiguous_local_time') return photo.capturedLocal + ' (repeated hour)';
    if (photo.timeIssue === 'skipped_local_time') return photo.capturedLocal + ' (skipped local time)';
    return photo.capturedLocal ? photo.capturedLocal + ' (zone unknown)' : 'No capture time';
}

function photoTime(photo, now = new Date()) {
    const date = new Date(photo.capturedAt ?? '');
    if (!Number.isFinite(date.getTime())) return photoTimeTitle(photo);

    // Use the viewer's calendar dates for days, even across a daylight-saving change.
    const localDay = value => Date.UTC(value.getFullYear(), value.getMonth(), value.getDate());
    const days = (localDay(date) - localDay(now)) / 86400000;
    const minutes = Math.trunc((date - now) / 60000);
    const span = Math.abs(days);
    if (span >= 365) return relativeTime.format(Math.trunc(days / 365), 'year');
    if (span >= 30) return relativeTime.format(Math.min(11, Math.abs(Math.trunc(days / 30))) * Math.sign(days), 'month');
    if (span) return relativeTime.format(days, 'day');
    if (Math.abs(minutes) >= 60) return relativeTime.format(Math.trunc(minutes / 60), 'hour');
    if (minutes) return relativeTime.format(minutes, 'minute');
    return 'Just now';
}

const countdownFormat = new Intl.RelativeTimeFormat('en', { numeric: 'always' });

function expiryLabel(ms) {
    if (ms <= 0) return 'Expired';
    for (const [unit, duration] of [['day', 86400000], ['hour', 3600000], ['minute', 60000]]) {
        if (ms >= duration) return countdownFormat.format(Math.round(ms / duration), unit);
    }
    return 'in less than a minute';
}

function photoPopup(photo, openGallery) {
    const popup = document.createElement('figure');
    popup.className = 'map-photo';
    const image = document.createElement('img');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'gallery-trigger';
    button.setAttribute('aria-label', 'Open ' + photo.name + ' in photo gallery');
    button.addEventListener('click', () => openGallery(photo, button));
    image.src = photo.mapPreviewUrl;
    image.decoding = 'async';
    image.alt = photo.name;
    image.title = photoTimeTitle(photo);
    image.width = 224;
    image.height = 140;
    const caption = document.createElement('figcaption');
    const title = document.createElement('strong');
    title.textContent = photoName(photo);
    caption.append(title);
    const time = document.createElement('p');
    time.className = 'small text-secondary mb-0';
    time.textContent = photoTime(photo);
    time.title = photoTimeTitle(photo);
    caption.append(time);
    const comment = document.createElement('p');
    comment.className = 'photo-comment mb-0';
    if (!hasComment(photo)) comment.classList.add('photo-comment-empty');
    comment.textContent = photoComment(photo);
    caption.append(comment);
    button.append(image);
    popup.append(button, caption);
    return popup;
}

function loadMaps() {
    return new Promise((resolve, reject) => {
        window.tracksMapsReady = resolve;
        const loader = document.createElement('script');
        const params = new URLSearchParams({
            key: config.mapsKey, loading: 'async', callback: 'tracksMapsReady',
        });
        loader.src = 'https://maps.googleapis.com/maps/api/js?' + params;
        loader.async = true;
        loader.onerror = reject;
        document.head.append(loader);
    }).finally(() => { delete window.tracksMapsReady; });
}

createApp({
    data: () => ({
        photos, located, lastTrail: config.lastTrail, files: [], uploadLabel: config.uploadLabel,
        dragging: false, busy: false, checking: false, message: '', mapMessage: '',
        shareUrl: config.sharePath ? new URL(config.sharePath, window.location.origin).href : '',
        copied: false, mapReady: false,
        expiryMs: config.expiresAt == null ? null : config.expiresAt * 1000,
        nowMs: Date.now(),
        visibility: 'public',
        galleryIndex: null, galleryError: false, galleryTrigger: null, swipeStart: null,
        wheelDistance: 0, wheelAt: 0, wheelBlockedUntil: 0,
        replayIndex: null, playing: false, stopCount: ordered.length,
        placeNames: {},
        placeMessage: '',
        groups: [
            { name: 'Timeline', photos: ordered },
            { name: 'Location without a reliable time', photos: located.filter(photo => !photo.capturedAt) },
            { name: 'No location', photos: [
                ...orderedByCapture.filter(photo => photo.lat === null),
                ...(photos?.filter(photo => photo.lat === null && !photo.capturedAt) ?? []),
            ] },
        ].filter(group => group.photos.length),
    }),
    computed: {
        expired() { return this.expiryMs !== null && this.nowMs >= this.expiryMs; },
        expiryText() { return expiryLabel(this.expiryMs - this.nowMs); },
        expiryTitle() { return this.expiryMs === null ? '' : exactTime.format(this.expiryMs); },
        galleryPhotos() { return this.groups.flatMap(group => group.photos); },
        galleryPhoto() { return this.galleryIndex === null ? null : this.galleryPhotos[this.galleryIndex]; },
        replayPhoto() { return this.replayIndex === null ? null : ordered[this.replayIndex]; },
        usesLocalPlaces() {
            return this.located.some(photo => photo.localPlace && !this.placeNames[locationKey(photo)]);
        },
    },
    beforeUnmount() {
        this.pauseReplay();
        clearTimeout(copyTimer);
        clearTimeout(expiryTimer);
        document.removeEventListener('visibilitychange', this.refreshExpiry);
    },
    async mounted() {
        if (this.expiryMs !== null) {
            this.refreshExpiry();
            document.addEventListener('visibilitychange', this.refreshExpiry);
        }
        if (this.expired || !located.length) return;
        if (!config.mapsKey || !config.mapId) {
            this.mapMessage = 'Google Maps is not configured.';
            return;
        }
        try {
            const timeout = setTimeout(() => {
                this.mapMessage = 'Google Maps is taking longer than expected. The photo list is still available.';
            }, 12000);
            window.gm_authFailure = () => { this.mapMessage = 'Google Maps could not authorize this site.'; };
            try {
                await loadMaps();
                void this.loadPlaceNames();
                const { Map, InfoWindow, Polyline } = await google.maps.importLibrary('maps');
                const { AdvancedMarkerElement, PinElement } = await google.maps.importLibrary('marker');
                const { LatLngBounds } = await google.maps.importLibrary('core');
                map = new Map(document.getElementById('map'), { mapId: config.mapId });
                info = new InfoWindow();
                const bounds = new LatLngBounds();
                for (const photo of located) {
                    const position = { lat: photo.lat, lng: photo.lng };
                    const pin = new PinElement({ glyphText: photo.stop ? String(photo.stop) : '•' });
                    const marker = new AdvancedMarkerElement({ map, position, title: photo.name });
                    markers.set(photo.index, marker);
                    marker.append(pin);
                    marker.addListener('click', () => this.focus(photo));
                    bounds.extend(position);
                }
                if (located.every(photo => photo.lat === located[0].lat && photo.lng === located[0].lng)) {
                    map.setCenter(located[0]);
                    map.setZoom(13);
                } else {
                    map.fitBounds(bounds, 48);
                }
                if (ordered.length > 1) {
                    routeLine = new Polyline({
                        map, path: ordered.map(positionOf), geodesic: true,
                        strokeOpacity: 0,
                        icons: [{ icon: { path: 'M 0,-1 0,1', strokeOpacity: 1, strokeColor: '#650bcf', scale: 3 }, repeat: '15px' }],
                    });
                }
                this.mapReady = true;
                if (this.replayPhoto) this.updateReplayMap();
            } finally {
                clearTimeout(timeout);
            }
        } catch {
            this.mapMessage = 'Google Maps could not load. You can still view the photos and coordinates.';
        }
    },
    methods: {
        refreshExpiry() {
            clearTimeout(expiryTimer);
            this.nowMs = Date.now();
            const left = this.expiryMs - this.nowMs;
            if (left <= 0) {
                this.pauseReplay();
                if (this.galleryIndex !== null) this.closeGallery();
                return;
            }
            // Refresh once a minute and exactly at the deadline.
            expiryTimer = setTimeout(() => this.refreshExpiry(), Math.min(left, 60000));
        },
        openGallery(photo, trigger) {
            const index = this.galleryPhotos.findIndex(item => item.index === photo.index);
            if (index < 0 || this.expired) return;
            this.pauseReplay();
            this.galleryTrigger = trigger;
            this.selectGallery(index);
            this.$refs.gallery.showModal();
        },
        selectGallery(index) {
            if (index < 0 || index >= this.galleryPhotos.length) return;
            this.galleryIndex = index;
            this.galleryError = false;
            this.$nextTick(() => this.$refs.gallery?.querySelector('[aria-current="true"]')
                ?.scrollIntoView({ block: 'nearest', inline: 'nearest' }));
        },
        stepGallery(direction) {
            if (this.galleryIndex !== null) this.selectGallery(this.galleryIndex + direction);
        },
        closeGallery() {
            this.$refs.gallery?.close();
        },
        galleryClosed() {
            if (this.$refs.gallery?.open) return;
            this.galleryIndex = null;
            this.galleryError = false;
            this.swipeStart = null;
            this.wheelDistance = this.wheelAt = this.wheelBlockedUntil = 0;
            if (this.galleryTrigger?.isConnected) this.galleryTrigger.focus({ preventScroll: true });
            this.galleryTrigger = null;
        },
        galleryWheel(event) {
            if (event.ctrlKey) return;
            event.preventDefault();
            const now = performance.now();
            if (now < this.wheelBlockedUntil) return;
            const delta = Math.abs(event.deltaY) >= Math.abs(event.deltaX) ? event.deltaY : event.deltaX;
            if (now - this.wheelAt > 180 || Math.sign(this.wheelDistance) !== Math.sign(delta)) this.wheelDistance = 0;
            this.wheelAt = now;
            this.wheelDistance += delta * (event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? 100 : 1);
            if (Math.abs(this.wheelDistance) >= 40) {
                this.stepGallery(Math.sign(this.wheelDistance));
                this.wheelDistance = 0;
                this.wheelBlockedUntil = now + 400;
            }
        },
        galleryTouchStart(event) {
            const touch = event.touches.length === 1 ? event.touches[0] : null;
            this.swipeStart = touch ? [touch.clientX, touch.clientY] : null;
        },
        galleryTouchEnd(event) {
            if (!this.swipeStart) return;
            const [x, y] = this.swipeStart;
            this.swipeStart = null;
            const touch = event.changedTouches[0];
            const dx = touch.clientX - x;
            if (Math.abs(dx) >= 48 && Math.abs(dx) > Math.abs(touch.clientY - y)) this.stepGallery(-Math.sign(dx));
        },
        photoTime,
        photoTimeTitle,
        photoName,
        photoType,
        hasComment,
        photoComment,
        photoCoordinates(photo) {
            return photo.lat.toFixed(4) + ', ' + photo.lng.toFixed(4);
        },
        photoLocation(photo) {
            return this.placeNames[locationKey(photo)] ?? photo.localPlace ?? this.photoCoordinates(photo);
        },
        async loadPlaceNames() {
            this.placeMessage = 'Looking up place names…';
            try {
                const { Geocoder } = await google.maps.importLibrary('geocoding');
                const geocoder = new Geocoder();
                const uniqueLocations = new Map(located.map(photo => [locationKey(photo), photo]));
                let failed = 0;
                for (const [key, photo] of uniqueLocations) {
                    try {
                        const { results } = await geocoder.geocode({ location: positionOf(photo) });
                        const label = placeName(results);
                        if (label) this.placeNames[key] = label;
                        else failed++;
                    } catch (error) {
                        const status = geocodingStatus(error);
                        if (status === 'REQUEST_DENIED') {
                            this.placeMessage = 'Google denied place lookups (REQUEST_DENIED). Showing local results where available.';
                            return;
                        }
                        if (status === 'OVER_QUERY_LIMIT') {
                            this.placeMessage = 'Google’s geocoding quota was reached (OVER_QUERY_LIMIT). Showing local results where available.';
                            return;
                        }
                        failed++;
                    }
                }
                this.placeMessage = failed ? 'Some Google place names were unavailable. Showing local results where available.' : '';
            } catch {
                this.placeMessage = 'Google’s place lookup could not load. Showing local results where available.';
            }
        },
        updateReplayMap() {
            if (!map) return;
            const active = this.replayIndex !== null;
            const visible = active ? ordered.slice(0, this.replayIndex + 1) : ordered;
            routeLine?.setPath(visible.map(positionOf));
            for (const photo of located) {
                markers.get(photo.index).map = !active || visible.includes(photo) ? map : null;
            }
            info.close();
            if (active) map.panTo(positionOf(ordered[this.replayIndex]));
        },
        pauseReplay() {
            clearInterval(replayTimer);
            this.playing = false;
        },
        toggleReplay() {
            if (this.playing) {
                this.pauseReplay();
                return;
            }
            if (this.replayIndex === null || this.replayIndex === this.stopCount - 1) {
                this.replayIndex = 0;
                this.updateReplayMap();
            }
            this.playing = true;
            replayTimer = setInterval(() => {
                this.replayIndex++;
                this.updateReplayMap();
                if (this.replayIndex === this.stopCount - 1) this.pauseReplay();
            }, 2800);
        },
        stepReplay(direction) {
            this.pauseReplay();
            this.replayIndex = Math.max(0, Math.min((this.replayIndex ?? -1) + direction, this.stopCount - 1));
            this.updateReplayMap();
        },
        endReplay() {
            this.pauseReplay();
            this.replayIndex = null;
            this.updateReplayMap();
        },
        pick() { document.getElementById('photos').click(); },
        choose(event) {
            void this.add([...event.target.files]);
            event.target.value = '';
        },
        drop(event) {
            this.dragging = false;
            void this.add([...event.dataTransfer.files]);
        },
        async add(files) {
            if (this.busy || this.checking) return;
            this.checking = true;
            this.message = '';
            const errors = [];
            try {
                for (const file of files) {
                    if (this.files.length >= config.maxPhotos) {
                        errors.push('Choose up to ' + config.maxPhotos + ' photos per trail.');
                        break;
                    }
                    if (file.size > 8 * 1024 * 1024) {
                        errors.push(file.name + ' exceeds 8 MB.');
                        continue;
                    }
                    const mime = await imageMime(file).catch(() => null);
                    if (!mime || !Object.hasOwn(config.photoTypes, mime)) {
                        errors.push(file.name + ' could not be read as JPEG, PNG, or WebP.');
                        continue;
                    }
                    this.files.push(file);
                }
            } finally {
                this.message = errors.join(' ');
                this.checking = false;
            }
        },
        async upload() {
            if (this.busy || this.checking || !this.files.length) return;
            this.busy = true;
            this.message = '';
            try {
                if (!await window.tracksHuman.ensure()) return;
                const body = new FormData();
                body.append('visibility', this.visibility);
                for (const file of this.files) body.append('photos[]', file);
                const response = await fetch(config.uploadPath, {
                    method: 'POST', body,
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                });
                const result = await response.json().catch(() => ({}));
                if (result.code === 'human_required') window.tracksHuman.forget();
                if (response.status === 413) throw new Error('This batch exceeds the server’s upload limit. Try fewer photos.');
                if (response.status === 429) throw new Error('Too many uploads. Wait a minute and try again.');
                if (!response.ok) throw new Error(Object.values(result.errors ?? {}).flat()[0] || result.message || 'Upload failed. Try fewer or smaller photos.');
                window.location.assign(result.url);
            } catch (error) {
                this.message = error.message;
            } finally {
                this.busy = false;
            }
        },
        async share() {
            clearTimeout(copyTimer);
            try {
                await navigator.clipboard.writeText(this.shareUrl);
                this.copied = true;
                this.message = 'Link copied.';
                copyTimer = setTimeout(() => {
                    this.copied = false;
                    this.message = '';
                }, 2500);
            } catch {
                this.copied = false;
                document.getElementById('share-link').select();
                this.message = 'Copy the selected link to share this trail.';
            }
        },
        focus(photo) {
            if (this.replayIndex !== null) this.endReplay();
            if (!map) return;
            const position = { lat: photo.lat, lng: photo.lng };
            map.panTo(position);
            info.setPosition(position);
            info.setContent(photoPopup(photo, this.openGallery));
            info.open({ map });
        },
    },
}).mount('#app');
