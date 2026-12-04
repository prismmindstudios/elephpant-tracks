<?php

namespace App\Http\Controllers;

use App\LocalPlaces;
use App\PhotoMetadata;
use App\PhotoPreviews;
use App\TrailStorage;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

final class TrailController
{
    public function home(Request $request, TrailStorage $trails)
    {
        $lastCode = $request->cookie('tracks_last');
        $lastTrail = null;
        if (is_string($lastCode) && preg_match('/^'.TrailStorage::CODE_PATTERN.'$/D', $lastCode)) {
            $trail = $trails->read($lastCode);
            if ($trail && $trails->canView($trail, $request->user()?->id) && !$trails->expired($trail)) {
                $lastTrail = route('trails.show', $lastCode, false);
            }
        }
        return view('tracks', [
            'trail' => null,
            'lastTrail' => $lastTrail,
            'sharePath' => null,
            'expiresAt' => null,
        ]);
    }

    public function store(Request $request, PhotoMetadata $metadata, PhotoPreviews $previews, TrailStorage $trails)
    {
        $input = $request->validate([
            'photos' => 'required|array|min:1|max:'.config('tracks.max_photos'),
            'photos.*' => 'required|file|max:8192',
            'visibility' => 'sometimes|in:public,private',
        ]);
        $userId = $request->user()?->id;
        $visibility = $input['visibility'] ?? 'public';
        abort_if($visibility === 'private' && $userId === null, 403, 'Sign in to create a private trail.');

        $uploads = $this->inspectPhotos($request, $previews);

        // The encrypted visitor cookie exists independently of the share link.
        $visitor = $request->cookie('tracks_visitor') ?? bin2hex(random_bytes(16));
        $root = storage_path('app/trails');
        File::ensureDirectoryExists($root, 0700);
        $code = $this->reserveCode($root);
        $directory = "$root/$code";

        try {
            $photos = $this->processPhotos($uploads, $metadata, $previews, $directory);
            $manifest = [
                'owner' => $visitor,
                'userId' => $userId,
                'visibility' => $visibility,
                'createdAt' => time(),
                'photos' => $photos,
                'nextPhotoIndex' => count($photos),
            ];
            if ($userId === null) {
                $trails->save($code, $manifest);
            } else {
                $trails->withAccount($userId, fn () => $trails->save($code, $manifest));
            }
        } catch (\Throwable $error) {
            File::deleteDirectory($directory);
            if ($error instanceof ValidationException || $error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $error;
            }
            report($error);
            abort(503, 'Photo processing is unavailable. Please try again later.');
        }

        $response = response()->json(['url' => route('trails.show', $code, false)], 201);
        return $response
            ->withCookie(Cookie::make('tracks_visitor', $visitor, 60 * 24 * 30))
            ->withCookie(Cookie::make('tracks_last', $code, 60 * 24 * 30));
    }

    public function addPhotos(Request $request, string $code, TrailStorage $trails)
    {
        $trail = $this->ownedTrail($request, $code, $trails);
        return response()->view('tracks', [
            'trail' => null, 'lastTrail' => null, 'sharePath' => null, 'expiresAt' => null,
            'appendCode' => $code,
            'remainingPhotos' => max(0, config('tracks.max_photos') - count($trail['photos'])),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function append(Request $request, string $code, PhotoMetadata $metadata, PhotoPreviews $previews, TrailStorage $trails)
    {
        $trail = $this->ownedTrail($request, $code, $trails);
        $input = $request->validate([
            'photos' => 'required|array|min:1|max:'.config('tracks.max_photos'),
            'photos.*' => 'required|file|max:8192',
        ]);
        $this->checkCapacity($trail, count($input['photos']));
        $uploads = $this->inspectPhotos($request, $previews);
        $staging = storage_path('app/trail-staging/'.bin2hex(random_bytes(16)));
        File::ensureDirectoryExists($staging, 0700);
        try {
            $photos = $this->processPhotos($uploads, $metadata, $previews, $staging);
            // Keep expensive image processing outside the manifest lock.
            Cache::lock("trail:$code", 30)->block(5, function () use ($request, $trails, $code, $staging, $photos): void {
                $trail = $this->ownedTrail($request, $code, $trails);
                $this->checkCapacity($trail, count($photos));
                $next = max($trail['nextPhotoIndex'] ?? 0, $trail['photos'] ? max(array_keys($trail['photos'])) + 1 : 0);
                $moved = [];
                try {
                    foreach ($photos as $index => $photo) {
                        foreach (['image', ...array_map(fn ($kind) => "$kind.webp", array_keys(PhotoPreviews::SIZES))] as $suffix) {
                            $target = $trails->directory($code)."/$next.$suffix";
                            if (!rename("$staging/$index.$suffix", $target)) {
                                throw new \RuntimeException('Could not move the new photo into the trail.');
                            }
                            $moved[] = $target;
                        }
                        $photo['index'] = $next;
                        $trail['photos'][$next++] = $photo;
                    }
                    $trail['nextPhotoIndex'] = $next;
                    $trails->save($code, $trail);
                } catch (\Throwable $error) {
                    File::delete($moved);
                    throw $error;
                }
            });
        } finally {
            File::deleteDirectory($staging);
        }
        return response()->json(['url' => route('trails.show', $code, false)], 201);
    }

    private function checkCapacity(array $trail, int $incoming): void
    {
        $remaining = max(0, config('tracks.max_photos') - count($trail['photos']));
        if ($incoming > $remaining) {
            throw ValidationException::withMessages(['photos' => "This trail has room for $remaining more photos."]);
        }
    }

    private function ownedTrail(Request $request, string $code, TrailStorage $trails): array
    {
        $trail = $trails->read($code);
        abort_unless($request->user() && ($trail['userId'] ?? null) === $request->user()->id, 404);
        return $trail;
    }

    private function inspectPhotos(Request $request, PhotoPreviews $previews): array
    {
        $uploads = [];
        foreach (array_values($request->file('photos')) as $index => $image) {
            try {
                $uploads[] = [$image, $previews->inspect($image->getRealPath())];
            } catch (DomainException $error) {
                throw ValidationException::withMessages(["photos.$index" => $image->getClientOriginalName().' '.$error->getMessage()]);
            }
        }
        return $uploads;
    }

    private function processPhotos(array $uploads, PhotoMetadata $metadata, PhotoPreviews $previews, string $directory): array
    {
        $photos = [];
        foreach ($uploads as $index => [$image, $mime]) {
            $path = $image->getRealPath();
            try {
                $previews->generate($path, $mime, $directory, $index);
            } catch (DomainException $error) {
                throw ValidationException::withMessages(["photos.$index" => $image->getClientOriginalName().' '.$error->getMessage()]);
            }
            $photo = $metadata->read($path);
            $photo['index'] = $index;
            $photo['name'] = mb_scrub(basename($image->getClientOriginalName()), 'UTF-8');
            $photo['mime'] = $mime;
            $image->move($directory, "$index.image");
            $photos[] = $photo;
        }
        return $photos;
    }

    public function show(Request $request, string $code, LocalPlaces $places, TrailStorage $trails)
    {
        $trail = $this->load($request, $code, $trails);
        $private = ($trail['visibility'] ?? 'public') === 'private';
        $photos = array_values($trail['photos']);
        foreach ($photos as &$photo) {
            $photo['url'] = route('trails.photo', [$code, $photo['index']], false);
            $photo['thumbnailUrl'] = route('trails.preview', [$code, $photo['index'], 'small'], false);
            $photo['mapPreviewUrl'] = route('trails.preview', [$code, $photo['index'], 'map'], false);
            if (isset($photo['lat'], $photo['lng'])) {
                $photo['localPlace'] = $places->nearby($photo['lat'], $photo['lng']);
            }
        }
        unset($photo);

        return response()->view('tracks', [
            'trail' => $photos, 'lastTrail' => null,
            'sharePath' => $private ? null : route('trails.show', $code, false),
            'privateTrail' => $private,
            'expiresAt' => $trails->expiresAt($trail),
        ])->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'private, no-store');
    }

    public function photo(Request $request, string $code, string $index, TrailStorage $trails)
    {
        $photo = $this->loadPhoto($request, $code, $index, $trails);
        return $this->imageResponse($trails->directory($code)."/$index.image", $photo['mime']);
    }

    public function preview(Request $request, string $code, string $index, string $kind, TrailStorage $trails, PhotoPreviews $previews)
    {
        $this->loadPhoto($request, $code, $index, $trails);
        $directory = $trails->directory($code);
        $path = "$directory/$index.$kind.webp";
        if (!is_file($path)) {
            // Legacy trails get both sizes on first view. Deletion and visibility changes use this same lock.
            $ready = Cache::lock("trail:$code", 120)->block(5, function () use ($request, $trails, $previews, $code, $index, $directory, $path) {
                $this->loadPhoto($request, $code, $index, $trails);
                if (is_file($path)) {
                    return true;
                }
                $source = "$directory/$index.image";
                abort_unless(is_file($source), 404);
                $failure = "preview-unavailable:$code:$index";
                if (Cache::has($failure)) {
                    return false;
                }
                try {
                    $previews->generate($source, $previews->inspect($source), $directory, (int) $index);
                    return true;
                } catch (DomainException $error) {
                    report($error);
                    Cache::put($failure, true, 600);
                    return false;
                }
            });
            $this->loadPhoto($request, $code, $index, $trails);
            if (!$ready) {
                return $this->imageResponse(public_path('preview-unavailable.svg'), 'image/svg+xml');
            }
        }
        return $this->imageResponse($path, 'image/webp');
    }

    private function loadPhoto(Request $request, string $code, string $index, TrailStorage $trails): array
    {
        $photo = $this->load($request, $code, $trails)['photos'][$index] ?? null;
        abort_unless($photo && (string) $photo['index'] === $index, 404);
        return $photo;
    }

    private function imageResponse(string $path, string $mime)
    {
        abort_unless(is_file($path), 404);
        return response()->file($path, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ])->setPrivate();
    }

    public function deletePhoto(Request $request, string $code, string $index, TrailStorage $trails)
    {
        $trails->deletePhoto($code, $index, $request->user()->id);
        return redirect()->route('account.trails')->with('status', 'Photo deleted.');
    }

    public function visibility(Request $request, string $code, TrailStorage $trails)
    {
        $visibility = $request->validate(['visibility' => 'required|in:public,private'])['visibility'];
        $trails->setVisibility($code, $request->user()->id, $visibility);
        return redirect()->route('account.trails')->with('status', 'Trail visibility updated.');
    }

    public function delete(Request $request, string $code, TrailStorage $trails)
    {
        $trails->deleteTrail($code, $request->user()->id);
        return redirect()->route('account.trails')->with('status', 'Trail deleted.');
    }

    private function reserveCode(string $root): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $code = '';
            for ($index = 0; $index < 6; $index++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $directory = "$root/$code";
            // mkdir reserves the name without a check-then-create race.
            if (@mkdir($directory, 0700)) {
                return $code;
            }
            if (!is_dir($directory) && !is_link($directory) && !is_file($directory)) {
                break;
            }
        }

        abort(503, 'Could not reserve a trail link. Try again.');
    }

    private function load(Request $request, string $code, TrailStorage $trails): array
    {
        $trail = $trails->read($code);
        abort_unless($trail && $trails->canView($trail, $request->user()?->id), 404);
        abort_if($trails->expired($trail), 410, 'This guest trail expired after 72 hours.');
        return $trail;
    }
}
