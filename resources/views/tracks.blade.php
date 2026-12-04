<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>ElePHPant Tracks</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap-5.3.9/bootstrap.min.css') }}">
    <link rel="stylesheet" href="{{ asset('tracks.css') }}?v={{ filemtime(public_path('tracks.css')) }}">
</head>
<body>
    <header class="container d-flex justify-content-between align-items-center gap-3 py-4">
        <a href="{{ route('home', absolute: false) }}"><img class="wordmark" src="{{ asset('elephpant-tracks-wordmark.png') }}" width="520" height="119" alt="ElePHPant Tracks"></a>
        @auth
            <a href="{{ route('account.trails', absolute: false) }}" class="text-nowrap">My trails</a>
        @else
            <a href="{{ route('login', absolute: false) }}" class="text-nowrap">Sign in</a>
        @endauth
    </header>
    <main id="app" class="container pb-5" v-cloak>
        <section v-if="!photos" class="upload mx-auto text-center">
            @isset($appendCode)
                <h1>Add photos to your trail</h1>
                <p><a href="{{ route('trails.show', $appendCode, false) }}">Back to trail</a></p>
            @else
                <h1>Follow your photo trail</h1>
            @endisset
            @if (($remainingPhotos ?? 1) === 0)
                <p>This trail is full. Remove a photo from My trails to make room.</p>
            @else
            <p class="lead">Drop your photos on a map and see the trip in order.</p>
            <div class="drop-zone" :class="{ 'is-dragging': dragging }"
                 @dragover.prevent="dragging = true" @dragleave.prevent="dragging = false" @drop.prevent="drop">
                <label for="photos" class="drop-title">Drag and drop photos here</label>
                <p class="small mt-2">Up to {{ $remainingPhotos ?? config('tracks.max_photos') }} JPEG, PNG, or WebP files, up to 8 MB and 48 megapixels each</p>
                <input id="photos" type="file" multiple accept="{{ implode(',', array_keys(config('tracks.photo_types'))) }}"
                       class="visually-hidden" tabindex="-1" @change="choose">
                <button type="button" class="btn btn-brand" :disabled="checking || busy" @click="pick">Choose photos</button>
            </div>
            <ul v-if="files.length" class="list-group mt-3 text-start">
                <li v-for="(file, index) in files" :key="index" class="list-group-item d-flex justify-content-between align-items-center gap-2">
                    <span class="text-break" v-text="file.name"></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="busy"
                            @click="files.splice(index, 1)" :aria-label="'Remove ' + file.name">Remove</button>
                </li>
            </ul>
            <p v-if="message" class="mt-3 text-danger" role="alert" v-text="message"></p>
            @if (auth()->check() && !isset($appendCode))
                <div v-if="files.length" class="mt-3">
                    <label for="new-trail-visibility" class="form-label">Trail visibility</label>
                    <select id="new-trail-visibility" class="form-select w-auto mx-auto" v-model="visibility" :disabled="busy">
                        <option value="public">Public (anyone with the link)</option>
                        <option value="private">Private (only you)</option>
                    </select>
                </div>
            @endif
            <button v-if="files.length" type="button" class="btn btn-brand mt-3" :disabled="busy || checking" @click="upload"
                    v-text="busy ? 'Uploading…' : uploadLabel"></button>
            @endif
            @unless(isset($appendCode))
            <p v-if="visibility === 'public'" class="small mt-3">Anyone with the link can view the uploaded photos and their locations.</p>
            @guest
                <p class="small"><strong>Guest trails expire after 72 hours.</strong> <a href="{{ route('login', absolute: false) }}">Create an account or sign in</a> to keep your trails.</p>
            @endguest
            <a v-if="lastTrail" :href="lastTrail">Return to your last trail</a>
            @endunless
        </section>
        <section v-else-if="expired">
            <h1>This trail has expired</h1>
            <p>Guest trails are available for 72 hours.</p>
            <a class="btn btn-brand" href="{{ route('home', absolute: false) }}">Create a new trail</a>
        </section>
        <section v-else>
            <div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-4">
                <div>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                        <h1 class="mb-0">Your photo trail</h1>
                        @include('partials.trail-visibility', ['private' => $privateTrail ?? false])
                    </div>
                    <p class="mb-0" v-text="photos.length + (photos.length === 1 ? ' photo' : ' photos')"></p>
                </div>
                <button v-if="shareUrl" type="button" class="btn btn-brand" @click="share">
                    Copy URL <span class="copy-check" aria-hidden="true" v-text="copied ? '✓' : ''"></span>
                </button>
            </div>
            <p v-if="message" role="status" v-text="message"></p>
            @if (!empty($privateTrail))
                <p class="alert alert-light">Private trail. Only you can open this trail and its photos.</p>
            @endif
            @if ($expiresAt !== null)
                <p class="alert alert-warning">Guest trails expire after 72 hours. This trail expires
                    <time datetime="{{ gmdate('c', $expiresAt) }}" :title="expiryTitle" tabindex="0" :aria-label="expiryText + ', ' + expiryTitle" v-text="expiryText"></time>.
                    <a href="{{ route('login', absolute: false) }}">Sign in from the browser that uploaded it</a> to keep it.
                </p>
            @endif
            <div class="row g-4">
                <div class="col-lg-8">
                    <section v-if="stopCount > 1" class="mb-3" aria-label="Trip replay">
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <button type="button" class="btn btn-brand" @click="toggleReplay"
                                    v-text="playing ? 'Pause' : (replayIndex === null ? 'Replay trip' : 'Play')"></button>
                            <template v-if="replayIndex !== null">
                                <button type="button" class="btn btn-outline-secondary" :disabled="replayIndex === 0" @click="stepReplay(-1)">Previous</button>
                                <button type="button" class="btn btn-outline-secondary" :disabled="replayIndex === stopCount - 1" @click="stepReplay(1)">Next</button>
                                <button type="button" class="btn btn-outline-secondary" @click="endReplay">Show full trail</button>
                            </template>
                        </div>
                        <article v-if="replayPhoto" class="stop mt-2 d-flex gap-3 align-items-center">
                            <button type="button" class="gallery-trigger" @click="openGallery(replayPhoto, $event.currentTarget)"
                                    :aria-label="'Open ' + replayPhoto.name + ' in photo gallery'">
                                <img :src="replayPhoto.thumbnailUrl" :alt="photoName(replayPhoto)" :title="photoTimeTitle(replayPhoto)" width="96" height="72" decoding="async">
                            </button>
                            <div aria-live="polite">
                                <strong v-text="'Stop ' + replayPhoto.stop + ' of ' + stopCount + ' · ' + photoName(replayPhoto)"></strong>
                                <div class="small text-secondary" :title="photoTimeTitle(replayPhoto)">
                                    <span v-text="photoTime(replayPhoto)"></span><span v-if="replayPhoto.timeSource === 'location_inferred'"> (inferred)</span>
                                </div>
                            </div>
                            <p class="photo-comment small mb-0" :class="{ 'photo-comment-empty': !hasComment(replayPhoto) }" v-text="photoComment(replayPhoto)"></p>
                        </article>
                    </section>
                    <div v-if="located.length" id="map" aria-label="Map of photo locations"></div>
                    <p v-if="mapMessage" class="alert alert-light mt-2" role="status" v-text="mapMessage"></p>
                    <p v-else-if="!located.length" class="alert alert-light">These photos don’t contain GPS coordinates.</p>
                    <div v-if="shareUrl" class="mt-3">
                        <label class="form-label" for="share-link">Read-only share link</label>
                        <input id="share-link" class="form-control" type="url" readonly :value="shareUrl" @focus="$event.target.select()">
                    </div>
                </div>
                <div class="col-lg-4">
                    <p v-if="placeMessage" class="small text-secondary" role="status" v-text="placeMessage"></p>
                    <p v-if="usesLocalPlaces" class="small text-secondary">Nearby city names from <a href="https://www.geonames.org/" rel="noreferrer">GeoNames</a>.</p>
                    <section v-for="group in groups" :key="group.name" class="mb-4">
                        <h2 class="h5" v-text="group.name"></h2>
                        <article v-for="photo in group.photos" :key="photo.index" class="stop d-flex gap-3 align-items-center">
                            <button type="button" class="gallery-trigger" @click="openGallery(photo, $event.currentTarget)"
                                    :aria-label="'Open ' + photo.name + ' in photo gallery'">
                                <img :src="photo.thumbnailUrl" :alt="photoName(photo)" :title="photoTimeTitle(photo)" width="60" height="60" loading="lazy" decoding="async">
                            </button>
                            <div class="min-width-0">
                                <button v-if="photo.lat !== null && mapReady" class="btn btn-link p-0 text-start text-break" type="button"
                                        @click="focus(photo)" v-text="(photo.stop ? photo.stop + '. ' : '') + photoName(photo)"></button>
                                <span v-else class="text-break" v-text="photoName(photo)"></span>
                                <span v-if="photoType(photo)" class="format-label ms-1" v-text="photoType(photo)"></span>
                                <div class="small text-secondary" :title="photoTimeTitle(photo)">
                                    <span v-text="photoTime(photo)"></span><span v-if="photo.timeSource === 'location_inferred'"> (inferred)</span>
                                </div>
                                <div v-if="photo.lat !== null" class="small text-secondary" v-text="photoLocation(photo)"></div>
                            </div>
                            <p class="photo-comment small mb-0" :class="{ 'photo-comment-empty': !hasComment(photo) }" v-text="photoComment(photo)"></p>
                        </article>
                    </section>
                </div>
            </div>
            <dialog ref="gallery" class="trail-gallery" aria-labelledby="gallery-title"
                    @close="galleryClosed" @keydown.left.prevent="stepGallery(-1)" @keydown.right.prevent="stepGallery(1)"
                    @keydown.home.prevent="selectGallery(0)" @keydown.end.prevent="selectGallery(galleryPhotos.length - 1)">
                <header class="gallery-header">
                    <div><h2 id="gallery-title">Photo gallery</h2>
                        <span v-if="galleryPhoto" aria-live="polite" v-text="(galleryIndex + 1) + ' of ' + galleryPhotos.length + ' · ' + photoName(galleryPhoto)"></span>
                    </div>
                    <button class="gallery-control" type="button" autofocus @click="closeGallery">Close</button>
                </header>
                <template v-if="galleryPhoto">
                    <div class="gallery-stage" @wheel="galleryWheel" @touchstart.passive="galleryTouchStart"
                         @touchend.passive="galleryTouchEnd" @touchcancel="swipeStart = null">
                        <img v-if="!galleryError" :key="galleryPhoto.index" :src="galleryPhoto.url" :alt="photoName(galleryPhoto)"
                             :data-index="galleryPhoto.index" decoding="async" v-on:error="Number($event.target.dataset.index) === galleryPhoto?.index && (galleryError = true)">
                        <p v-else role="status">This photo could not be loaded.</p>
                    </div>
                    <div class="gallery-navigation">
                        <button class="gallery-control" type="button" @click="stepGallery(-1)" :disabled="galleryIndex === 0" aria-label="Previous photo">‹</button>
                        <div class="gallery-details">
                            <div class="gallery-metadata" aria-label="Photo details">
                                <span v-if="photoType(galleryPhoto)" class="format-label" v-text="photoType(galleryPhoto)"></span>
                                <span v-if="galleryPhoto.lat !== null && galleryPhoto.lng !== null" class="format-label gallery-location"
                                      :title="photoCoordinates(galleryPhoto)">
                                    <span aria-hidden="true">📍</span>
                                    <span v-text="photoLocation(galleryPhoto)"></span>
                                </span>
                                <time v-if="galleryPhoto.capturedAt" class="format-label" :datetime="galleryPhoto.capturedAt"
                                      :title="photoTimeTitle(galleryPhoto)">
                                    <span aria-hidden="true">◷</span>
                                    <span v-text="photoTime(galleryPhoto)"></span><span v-if="galleryPhoto.timeSource === 'location_inferred'"> (inferred)</span>
                                </time>
                                <span v-else-if="galleryPhoto.capturedLocal" class="format-label" v-text="photoTime(galleryPhoto)"></span>
                            </div>
                            <p class="gallery-caption" v-text="photoComment(galleryPhoto)"></p>
                        </div>
                        <button class="gallery-control" type="button" @click="stepGallery(1)" :disabled="galleryIndex === galleryPhotos.length - 1" aria-label="Next photo">›</button>
                    </div>
                    <nav class="gallery-strip" aria-label="Choose a trail photo">
                        <button v-for="(item, position) in galleryPhotos" :key="item.index" type="button"
                                :aria-label="'Photo ' + (position + 1) + ': ' + photoName(item)"
                                :aria-current="position === galleryIndex ? 'true' : undefined" @click="selectGallery(position)">
                            <img :src="item.thumbnailUrl" alt="" width="64" height="44" decoding="async">
                        </button>
                    </nav>
                </template>
            </dialog>
        </section>
    </main>
    @if ($trail === null)
        @include('partials.human-dialog')
    @endif
    <noscript><p class="container">Enable JavaScript to upload photos and view trails.</p></noscript>
    <script>
        window.tracks = {{ Illuminate\Support\Js::from([
            'photos' => $trail,
            'expiresAt' => $expiresAt,
            'lastTrail' => $lastTrail,
            'sharePath' => $sharePath,
            'uploadPath' => isset($appendCode) ? route('trails.photos.append', $appendCode, false) : route('trails.store', absolute: false),
            'uploadLabel' => isset($appendCode) ? 'Add photos' : 'Create photo trail',
            'mapsKey' => config('tracks.maps_key'),
            'mapId' => config('tracks.map_id'),
            'maxPhotos' => $remainingPhotos ?? config('tracks.max_photos'),
            'photoTypes' => config('tracks.photo_types'),
        ]) }};
    </script>
    <script type="module" src="{{ asset('tracks.js') }}?v={{ filemtime(public_path('tracks.js')) }}"></script>
</body>
</html>
