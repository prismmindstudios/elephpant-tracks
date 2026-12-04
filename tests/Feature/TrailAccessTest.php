<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireHuman;
use App\Models\User;
use App\TrailStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TrailAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_access_expires_at_the_72_hour_boundary_and_prune_removes_files(): void
    {
        $this->seedTrail('gUeSt1', age: TrailStorage::GUEST_LIFETIME - 60);
        $this->seedTrail('oLd012', age: TrailStorage::GUEST_LIFETIME);
        $owner = User::create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $this->seedTrail('sAvEd1', $owner->id, age: TrailStorage::GUEST_LIFETIME + 60);

        $this->get('/trails/gUeSt1')->assertOk()->assertSee('Guest trails expire after 72 hours');
        $this->get('/trails/gUeSt1/photos/0')->assertOk();
        $this->get('/trails/guest1')->assertNotFound();
        $this->get('/uploads/gUeSt1')->assertNotFound();
        $this->get('/trails/oLd012')->assertStatus(410);
        $this->get('/trails/oLd012/photos/0')->assertStatus(410);

        $this->artisan('trails:prune')->assertExitCode(0);
        self::assertDirectoryDoesNotExist(storage_path('app/trails/oLd012'));
        self::assertDirectoryExists(storage_path('app/trails/gUeSt1'));
        $this->get('/trails/sAvEd1')->assertOk();
    }

    public function test_visibility_and_deletion_are_owner_only_including_direct_photo_urls(): void
    {
        $this->withSession([RequireHuman::SESSION_KEY => true]);
        $owner = User::create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $other = User::create(['email' => 'other@example.test', 'email_verified_at' => now()]);
        $this->seedTrail('TrAiL1', $owner->id, visibility: 'private');

        $this->get('/trails/TrAiL1')->assertNotFound();
        $this->get('/trails/TrAiL1/photos/0')->assertNotFound();
        $this->deleteJson('/trails/TrAiL1')->assertUnauthorized();

        $this->actingAs($other);
        $this->get('/trails/TrAiL1/photos/0')->assertNotFound();
        $this->patch('/trails/TrAiL1/visibility', ['visibility' => 'public'])->assertNotFound();
        $this->delete('/trails/TrAiL1/photos/0')->assertNotFound();
        $this->delete('/trails/TrAiL1')->assertNotFound();

        $this->actingAs($owner);
        $this->get('/trails/TrAiL1')->assertOk()->assertSee('Private trail.');
        $this->get('/trails/TrAiL1/photos/0')->assertOk();
        $this->patch('/trails/TrAiL1/visibility', ['visibility' => 'public'])->assertRedirect('/account/trails');
        $this->actingAs($other)->get('/trails/TrAiL1/photos/0')->assertOk();

        $this->actingAs($owner)->delete('/trails/TrAiL1/photos/0')->assertRedirect('/account/trails');
        $this->get('/trails/TrAiL1/photos/0')->assertNotFound();
        $this->get('/trails/TrAiL1/photos/1')->assertOk();
        self::assertFileDoesNotExist(storage_path('app/trails/TrAiL1/0.image'));

        $this->delete('/trails/TrAiL1')->assertRedirect('/account/trails');
        $this->get('/trails/TrAiL1/photos/1')->assertNotFound();
        self::assertDirectoryDoesNotExist(storage_path('app/trails/TrAiL1'));
    }

    public function test_account_deletion_requires_confirmation_and_removes_only_its_data(): void
    {
        $this->withSession([RequireHuman::SESSION_KEY => true]);
        $owner = User::create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $other = User::create(['email' => 'other@example.test', 'email_verified_at' => now()]);
        $this->seedTrail('oWnEr1', $owner->id, visibility: 'private');
        $this->seedTrail('oWnEr2', $owner->id);
        $this->seedTrail('oThEr1', $other->id);

        $this->actingAs($owner)->deleteJson('/account', ['confirmation' => 'delete'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
        $this->delete('/account', ['confirmation' => 'DELETE'])->assertRedirect('/');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
        $this->assertDatabaseHas('users', ['id' => $other->id]);
        self::assertDirectoryDoesNotExist(storage_path('app/trails/oWnEr1'));
        self::assertDirectoryDoesNotExist(storage_path('app/trails/oWnEr2'));
        self::assertDirectoryExists(storage_path('app/trails/oThEr1'));
    }

    public function test_legacy_previews_are_generated_only_after_authorization_and_revoked_with_the_original(): void
    {
        $this->withSession([RequireHuman::SESSION_KEY => true]);
        $owner = User::create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $this->seedTrail('Legacy', $owner->id, visibility: 'private');
        $root = storage_path('app/trails/Legacy');
        $url = '/trails/Legacy/photos/0';
        foreach (['small', 'map'] as $kind) {
            $this->get("$url/preview/$kind")->assertNotFound();
            self::assertFileDoesNotExist("$root/0.$kind.webp");
        }
        $this->actingAs($owner);
        foreach (['/preview/small', '/preview/map', ''] as $suffix) {
            $response = $this->get($url.$suffix)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
            self::assertTrue($response->headers->hasCacheControlDirective('private'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertFalse($response->headers->hasCacheControlDirective('public'));
        }
        $this->get("$url/preview/huge")->assertNotFound();
        $this->get('/trails/Legacy/photos/01/preview/map')->assertNotFound();
        $this->delete($url)->assertRedirect();
        foreach (['small', 'map'] as $kind) {
            self::assertFileDoesNotExist("$root/0.$kind.webp");
            $this->get("$url/preview/$kind")->assertNotFound();
        }
    }

    public function test_expiry_revokes_cached_previews_and_legacy_generation_preserves_the_clock(): void
    {
        $this->seedTrail('OldPic');
        $dir = storage_path('app/trails/OldPic');
        $path = "$dir/manifest.json";
        $manifest = json_decode(file_get_contents($path), true);
        unset($manifest['createdAt']);
        file_put_contents($path, json_encode($manifest));
        $created = time() - 3600;
        touch($path, $created);
        $url = '/trails/OldPic/photos/0/preview';
        $this->get("$url/map")->assertOk()->assertHeader('Content-Type', 'image/webp');
        self::assertSame($created, filemtime($path));
        touch($path, time() - TrailStorage::GUEST_LIFETIME);
        clearstatcache();
        foreach (['small', 'map'] as $kind) {
            $this->get("$url/$kind")->assertStatus(410);
        }
        $this->artisan('trails:prune')->assertExitCode(0);
        self::assertDirectoryDoesNotExist($dir);
    }

    public function test_legacy_photo_that_cannot_be_resized_has_a_lightweight_placeholder(): void
    {
        $this->seedTrail('Broken');
        file_put_contents(storage_path('app/trails/Broken/0.image'), 'damaged');
        $this->get('/trails/Broken/photos/0/preview/small')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->get('/trails/Broken/photos/0/preview/map')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    }

    public function test_cleanup_reclaims_abandoned_uploads_and_leaves_recent_or_damaged_saved_data_in_place(): void
    {
        $trails = app(TrailStorage::class);
        foreach (['OldDir', 'NewDir', 'Damage'] as $code) {
            mkdir($trails->directory($code), 0700, true);
        }
        file_put_contents($trails->directory('Damage').'/manifest.json', '{');
        touch($trails->directory('OldDir'), time() - 4 * 86400);
        touch($trails->directory('Damage'), time() - 4 * 86400);
        $this->get('/trails/Damage')->assertNotFound();
        $this->artisan('trails:prune')->assertExitCode(0);
        self::assertDirectoryDoesNotExist($trails->directory('OldDir'));
        self::assertDirectoryExists($trails->directory('NewDir'));
        self::assertDirectoryExists($trails->directory('Damage'));
    }

    private function seedTrail(string $code, ?int $userId = null, int $age = 0, string $visibility = 'public'): void
    {
        $directory = storage_path('app/trails/'.$code);
        mkdir($directory, 0700, true);
        $photos = [];
        foreach ([0, 1] as $index) {
            $photos[] = ['index' => $index, 'name' => "test-$index.png", 'mime' => 'image/png', 'lat' => null, 'lng' => null];
            file_put_contents("$directory/$index.image", base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGNsYGhgYGBgYmBgYGBgAAAMKgEEhS+DLgAAAABJRU5ErkJggg=='));
        }
        app(TrailStorage::class)->save($code, [
            'owner' => 'visitor', 'userId' => $userId, 'visibility' => $visibility,
            'createdAt' => time() - $age, 'photos' => $photos,
        ]);
    }
}
