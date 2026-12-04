<?php

namespace App;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

final class TrailStorage
{
    public const CODE_PATTERN = '[A-Za-z0-9]{6}';
    public const GUEST_LIFETIME = 72 * 3600;

    public function read(string $code): ?array
    {
        $path = $this->directory($code).'/manifest.json';
        if (!is_file($path) || ($contents = @file_get_contents($path)) === false) {
            return null;
        }
        $trail = json_decode($contents, true);
        if (!is_array($trail['photos'] ?? null) || (isset($trail['createdAt']) && !is_int($trail['createdAt']))) {
            return null;
        }
        // Existing guest uploads use the original manifest's modification time.
        if (!isset($trail['createdAt'])) {
            $created = @filemtime($path);
            if ($created === false) {
                return null;
            }
            $trail['createdAt'] = $created;
        }
        return $trail;
    }

    public function save(string $code, array $trail): void
    {
        $contents = json_encode($trail, JSON_THROW_ON_ERROR);
        $directory = $this->directory($code);
        $temporary = $directory.'/.manifest-'.bin2hex(random_bytes(16));
        try {
            if (file_put_contents($temporary, $contents) !== strlen($contents)
                || !chmod($temporary, 0600)
                || !rename($temporary, "$directory/manifest.json")) {
                throw new \RuntimeException('Could not save the trail manifest.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function directory(string $code): string
    {
        return storage_path('app/trails/'.$code);
    }

    public function expiresAt(array $trail): ?int
    {
        return isset($trail['userId']) ? null : $trail['createdAt'] + self::GUEST_LIFETIME;
    }

    public function expired(array $trail): bool
    {
        $expiry = $this->expiresAt($trail);
        return $expiry !== null && $expiry <= time();
    }

    public function canView(array $trail, ?int $userId): bool
    {
        return ($trail['visibility'] ?? 'public') === 'public'
            || ($userId !== null && ($trail['userId'] ?? null) === $userId);
    }

    public function withAccount(int $userId, callable $operation): mixed
    {
        return Cache::lock("trail-account:$userId", 120)->block(5, function () use ($userId, $operation) {
            abort_unless(User::whereKey($userId)->exists(), 401);
            return $operation();
        });
    }

    public function claim(?string $visitor, int $userId): void
    {
        if ($visitor === null) {
            return;
        }

        foreach ($this->codes() as $code) {
            $snapshot = $this->read($code);
            if (!$snapshot || isset($snapshot['userId']) || ($snapshot['owner'] ?? null) !== $visitor) {
                continue;
            }
            Cache::lock("trail:$code", 30)->block(5, function () use ($code, $visitor, $userId): void {
                $trail = $this->read($code);
                if ($trail && !isset($trail['userId']) && ($trail['owner'] ?? null) === $visitor && !$this->expired($trail)) {
                    $trail['userId'] = $userId;
                    $this->save($code, $trail);
                }
            });
        }
    }

    public function ownedBy(int $userId): array
    {
        $saved = [];
        foreach ($this->codes() as $code) {
            $trail = $this->read($code);
            if (($trail['userId'] ?? null) === $userId) {
                $saved[$code] = $trail;
            }
        }
        uasort($saved, fn (array $a, array $b) => $b['createdAt'] <=> $a['createdAt']);
        return $saved;
    }

    public function deletePhoto(string $code, string $index, int $userId): void
    {
        Cache::lock("trail:$code", 30)->block(5, function () use ($code, $index, $userId): void {
            $trail = $this->read($code);
            abort_unless(($trail['userId'] ?? null) === $userId, 404);
            $photo = $trail['photos'][$index] ?? null;
            abort_unless($photo && (string) $photo['index'] === $index, 404);
            $trail['nextPhotoIndex'] ??= max(array_keys($trail['photos'])) + 1;
            unset($trail['photos'][$index]);
            $this->save($code, $trail);
            $base = $this->directory($code)."/$index";
            $paths = [$base.'.image'];
            foreach (array_keys(PhotoPreviews::SIZES) as $kind) {
                $paths[] = "$base.$kind.webp";
            }
            foreach ($paths as $path) {
                if (is_file($path) && !File::delete($path)) {
                    report(new \RuntimeException("Could not delete stored file $path."));
                }
            }
        });
    }

    public function setVisibility(string $code, int $userId, string $visibility): void
    {
        Cache::lock("trail:$code", 30)->block(5, function () use ($code, $userId, $visibility): void {
            $trail = $this->read($code);
            abort_unless(($trail['userId'] ?? null) === $userId, 404);
            $trail['visibility'] = $visibility;
            $this->save($code, $trail);
        });
    }

    public function deleteTrail(string $code, int $userId): void
    {
        Cache::lock("trail:$code", 30)->block(5, function () use ($code, $userId): void {
            $trail = $this->read($code);
            abort_unless(($trail['userId'] ?? null) === $userId, 404);
            $this->remove($code);
        });
    }

    public function deleteOwnedTrails(int $userId): void
    {
        foreach (array_keys($this->ownedBy($userId)) as $code) {
            $code = (string) $code;
            Cache::lock("trail:$code", 30)->block(5, function () use ($code, $userId): void {
                $trail = $this->read($code);
                if (($trail['userId'] ?? null) === $userId) {
                    $this->remove($code);
                }
            });
        }
    }

    private function remove(string $code): void
    {
        $trash = storage_path('app/trail-trash');
        File::ensureDirectoryExists($trash, 0700);
        $path = $trash.'/'.time().'-'.bin2hex(random_bytes(16));
        if (!@rename($this->directory($code), $path)) {
            throw new \RuntimeException("Could not remove trail $code.");
        }
        // The link is revoked atomically. The scheduler retries any failed disk cleanup.
        if (!File::deleteDirectory($path)) {
            report(new \RuntimeException("Could not clean files for removed trail $code."));
        }
    }

    public function prune(): int
    {
        foreach (File::glob(storage_path('app/trail-trash/*'), GLOB_ONLYDIR) ?: [] as $path) {
            // Leave recently moved directories to the request currently deleting them.
            if (preg_match('/^(\d+)-[0-9a-f]{32}$/D', basename($path), $parts)
                && (int) $parts[1] <= time() - 3600) {
                File::deleteDirectory($path);
            }
        }
        $removed = 0;
        foreach ($this->codes() as $code) {
            $snapshot = $this->read($code);
            if ($snapshot === null) {
                // A killed upload may leave private files without ever publishing a manifest.
                $directory = $this->directory($code);
                $modified = @filemtime($directory);
                if (!is_file("$directory/manifest.json") && $modified !== false && $modified <= time() - self::GUEST_LIFETIME) {
                    File::deleteDirectory($directory);
                }
                continue;
            }
            if (!$this->expired($snapshot)) {
                continue;
            }
            $removed += (int) Cache::lock("trail:$code", 30)->get(function () use ($code): bool {
                $trail = $this->read($code);
                return $trail && $this->expired($trail) && File::deleteDirectory($this->directory($code));
            });
        }
        return $removed;
    }

    private function codes(): iterable
    {
        foreach (File::glob($this->directory('*'), GLOB_ONLYDIR) ?: [] as $path) {
            $code = basename($path);
            if (preg_match('/^'.self::CODE_PATTERN.'$/D', $code)) {
                yield $code;
            }
        }
    }
}
