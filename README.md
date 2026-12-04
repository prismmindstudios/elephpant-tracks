# ElePHPant Tracks

A Laravel photo trail app with Vue, Bootstrap and Google Maps.

## Upgrade an existing installation

Extract the updated project into your existing project directory. Keep your
`.env`, app key, SQLite database, and `storage/` directory. On Chromebook Linux,
run these commands from the directory containing `artisan`:

```sh
sudo apt install php8.4-common php8.4-xml php8.4-mbstring php-imagick
composer install
php artisan route:clear
php artisan view:clear
```

Restart the PHP server so it loads the extensions. The package names above match PHP 8.4. Existing trails generate both
preview sizes on their first authorized preview request. This preserves the
original photo and the original guest deadline. This release adds no database
migration to the preceding version. Configure the reCAPTCHA keys below to enable uploads and account changes.

## Run the tests

Run `composer test` and `node --test tests/tracks.test.mjs`. The PHP suite uses
in-memory SQLite, temporary photo storage, a local mail transport, Imagick and small tagged image fixtures. Google credentials are optional for local development and testing.

## Run locally

Requires PHP 8.2 or later, PDO SQLite, PHP Fileinfo, Imagick 3.7 or later
with JPEG, PNG and WebP support, Composer, and the PHP EXIF, DOM, mbstring and zlib extensions. On Debian or Chromebook
Linux, run `sudo apt install php-common php-xml php-mbstring php-imagick`. For a new
installation:

```sh
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php -d upload_max_filesize=8M -d post_max_size=170M -d max_file_uploads=20 -S localhost:8000 -t public server.php
```

Open http://localhost:8000. Vue and Bootstrap are served locally from the versioned files in `public/vendor/`, which also contains their licenses. For Google Maps,
enable the Maps JavaScript API in a Google Cloud project with billing enabled,
create a map ID, and fill in `GOOGLE_MAPS_KEY` and `GOOGLE_MAPS_MAP_ID`.
Use a browser key restricted to the Maps JavaScript API and the site's HTTP referrers.
Without that configuration the photo list and coordinates still work.
For city and region labels in the sidebar, also enable the Geocoding API and
allow it in the browser key's API restrictions. The browser sends each unique
photo coordinate to Google for reverse geocoding. If Google is unavailable or
returns no place, the sidebar uses the nearest city in the bundled local
index within 20 km, marked “Near”. If there is no nearby match, it shows
coordinates. This applies to existing trails when their pages are refreshed.

The local index is derived from the GeoNames
[`cities5000.zip` and `countryInfo.txt` dumps](https://download.geonames.org/export/dump/),
licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
The app extracts names and coordinates, formats U.S. state abbreviations,
and groups entries by latitude for lookup. These are nearest city points.
For Nginx/PHP-FPM, point the document root at `public/` and align the upload limits
in both Nginx and PHP with the intended batch size.

Guest uploads support up to 20 JPEG, PNG or WebP files per trail, 8 MB per image.
The browser checks file signatures before upload. PHP checks the MIME type with
Fileinfo and verifies that the image header can be read. The name and browser MIME
hint can differ from the actual image content. Install PHP's Fileinfo extension if
it is missing. New uploads combine distinct embedded EXIF, IPTC, XMP and
image comment/description fields in the photo caption.
The encrypted visitor cookie identifies the guest for 30 days and the latest trail
cookie gives them a shortcut from the home page. Trails use a six-character,
case-sensitive base-62 share code at `/trails/{code}`. Copied URLs use the browser's current scheme,
host, and port. Set `APP_URL` to the deployment's public base URL for links
generated outside a web request. Any holder of a public trail URL can view the original photos and
their embedded metadata. Guest links and photo URLs expire 72 hours after upload,
independently of the visitor cookie. Existing guest manifests use their original
manifest modification time. Uploads and manifests live under `storage/app/trails`,
outside the public document root.

Uploads read embedded metadata entirely in PHP. The app reads EXIF/TIFF blocks
with `exif_read_data()`, JPEG IPTC captions with `iptcparse()`, XMP fields
with DOM and XPath, and PNG text chunks with PHP string and zlib functions.
GPS coordinates, capture time with its offset, GPS UTC time and available
captions feed the existing trail and replay. Original files and existing
trail manifests keep their metadata.

## Image previews, gallery and expiry

Imagick writes two private WebP files per photo. The sidebar and replay share
a preview up to 120 × 120 pixels, and map popups use one up to 448 × 280.
The preview uses the first frame, applies camera orientation, and strips
embedded profiles and metadata. Images fit proportionally inside their display
boxes. Clicking a sidebar, replay, or pin preview opens the selected original
in a full-window gallery on the trail page. The thumbnail strip includes all
photos in sidebar order. Use the arrows, scroll the preview, or swipe left or
right to browse. Escape or Close returns to the trail. Only the selected
original is requested.

Uploads allow up to 48 megapixels and 12,000 pixels per side, alongside the
8 MB file limit. A failed batch is rolled back. If an older photo cannot be
resized, the trail displays a placeholder linked to its original. Previews have
the same access and expiry checks as originals and are removed when photos,
trails or accounts are deleted.

A guest trail shows its remaining lifetime, such as “in 3 days” or “in 2 hours”.
Hover over the countdown to see the exact deadline in your browser’s time zone.
An open page switches to the expired view when its countdown ends.

## Google reCAPTCHA for uploads and account changes

Register a **reCAPTCHA v2 checkbox** website key for your domain. For the local
development server, add `localhost` to the key’s allowed domains. Use the
matching site key and the secret for Google’s `siteverify` endpoint. These
credentials are separate from Google Maps and Google sign-in.

Add the two values to your existing `.env`:

```dotenv
RECAPTCHA_SITE_KEY=your-checkbox-site-key
RECAPTCHA_SECRET_KEY=your-checkbox-secret-key
```

Run `php artisan config:clear` after changing these values. Laravel checks the
hostname returned by Google against the hostname in `APP_URL`. If the app
serves several hosts, set `RECAPTCHA_HOSTNAMES` to a comma-separated list of
allowed hostnames without schemes or ports and register them with Google.

The first upload, email or Google sign-in, or change to a trail or account
opens the checkbox. Laravel verifies the response and remembers success in
the current session, including across sign-in. Signing out or ending the
session clears the verification. Viewing shared photos, gallery previews and
maps never loads reCAPTCHA. Missing keys or a verification outage leave
unverified writes blocked while viewing and signing out remain available.

[Google checkbox setup](https://developers.google.com/recaptcha/docs/display) ·
[Server-side verification](https://developers.google.com/recaptcha/docs/verify)

## Accounts and email

Set `APP_URL` to the public base URL so email links point back to this installation.

Email sign-in uses a single-use link that expires in 30 minutes. With
`MAIL_MAILER=log`, look in `storage/logs/laravel.log` for the local test link.
Set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`,
`MAIL_PASSWORD`, and `MAIL_FROM_ADDRESS` for real email delivery.
Use log mail only for local testing.

To enable Google sign-in, create a Google OAuth web client and add the exact
callback URL, such as `http://localhost:8000/sign-in/google/callback`, to its
authorized redirect URIs. Set `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`,
and `GOOGLE_REDIRECT_URI` in `.env`. These credentials are separate from the
Google Maps key. Gmail and Google Workspace users can sign up directly with
Google. For other Google addresses, verify the mailbox by email first and
use **Connect Google** in **My trails**.

To claim unexpired guest trails by email, request a link from the uploading
browser and open the latest link there. Opening the link on another browser
signs you in without claiming that browser’s guest photos. Google sign-in can
also claim trails from the uploading browser. Account
owners can see all saved trails and delete photos from **My trails**. SQLite
stores accounts and activation tokens. Trail ownership stays with the private
manifest. Claiming a trail or creating it while signed in removes the guest expiry.
Signed-in users can set visibility at upload or change it from **My trails**,
where they can also permanently delete an entire trail.
Public trails are accessible to anyone with the URL. Private trails
and their direct photo URLs are accessible only to the signed-in owner.
Existing trails default to public. Account deletion removes the account,
its pending sign-in links, and every owned trail and photo.

Owners can add photos to a saved trail from **My trails → Add photos**. The
existing link and visibility still apply, and the 20-photo limit counts both
existing and new photos.

## Guest cleanup

Run `php artisan schedule:work` in a second terminal for local development.
On a server, add Laravel's scheduler to cron:

```cron
* * * * * cd /absolute/path/to/elephpant-tracks && /usr/bin/php artisan schedule:run
```

The scheduled `trails:prune` command removes expired guest trails and expired
email tokens hourly. You can also run `php artisan trails:prune` directly.
Guest links stop working at 72 hours even if the cleanup command has yet to run.

Replay plays the dated stops in UTC order with a preview and the embedded comment.
Use Previous, Next, or Pause to control it, and Show full trail to restore all pins.
Photos with ambiguous or missing times retain map pins outside the timed replay.

## Enable offline time-zone inference

You can use the app without this setup for images that already have an EXIF offset
or a complete GPS UTC timestamp. To infer a zone from coordinates when neither
is available, install the Timezone Boundary Builder land polygons once:

```sh
curl -fL https://github.com/evansiroky/timezone-boundary-builder/releases/latest/download/timezones.geojson.zip -o timezones.geojson.zip
python3 scripts/install-timezones.py timezones.geojson.zip
```

The release archive is a separate download and is not included in this ZIP.
Python is used only to prepare the local polygon index. Laravel and PHP perform
the lookup and UTC conversion without sending the coordinates to a time-zone API.
This assumes the camera clock was set to the local time and uses the installed
boundary snapshot. Repeated and skipped local times remain unresolved.

New upload manifests save the original capture time, EXIF offset, and GPS time
alongside the resolved UTC time, inferred IANA zone when applicable, and time
source. These fields can move into a database if trail storage moves to a database. Re-upload
photos to resolve time zones for trails created before the dataset was installed.

To verify the flow, upload geotagged images in reverse order and check the numbered
timeline; include a file without GPS. Open the share URL in a private window
to verify guest access, keeping the code's capitalization intact.
For optional demo preparation, the following external command writes sample tags.
The app and test suite read images without ExifTool.

```sh
exiftool -overwrite_original -EXIF:DateTimeOriginal='2026:06:12 14:30:00' -EXIF:OffsetTimeOriginal='-07:00' los-angeles_sample.png
```
