<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireHuman;
use App\Models\User;
use App\TrailStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

final class TrailAppendTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_a_verified_owner_can_append_and_existing_photo_urls_are_preserved(): void
    {
        config(['tracks.max_photos' => 2]);
        $owner = User::create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $other = User::create(['email' => 'other@example.test', 'email_verified_at' => now()]);
        $this->actingAs($owner)->withSession([RequireHuman::SESSION_KEY => true]);
        $url = $this->postJson('/trails', ['photos' => [$this->photo()], 'visibility' => 'private'])
            ->assertCreated()->json('url');
        $this->actingAs($other)->get($url.'/photos/add')->assertNotFound();
        $this->postJson($url.'/photos', ['photos' => [$this->photo()]])->assertNotFound();

        $this->actingAs($owner)->withSession([RequireHuman::SESSION_KEY => false]);
        $this->postJson($url.'/photos', ['photos' => [$this->photo()]])->assertForbidden();
        $this->withSession([RequireHuman::SESSION_KEY => true]);
        $this->get($url.'/photos/add')->assertOk()->assertSee('Add photos to your trail');
        $this->postJson($url.'/photos', ['photos' => [$this->photo()]])->assertCreated()->assertJsonPath('url', $url);
        $this->get($url.'/photos/0')->assertOk();
        $this->get($url.'/photos/1/preview/small')->assertOk();
        $this->postJson($url.'/photos', ['photos' => [$this->photo()]])->assertUnprocessable();
        $this->delete($url.'/photos/1')->assertRedirect();
        $this->postJson($url.'/photos', ['photos' => [$this->photo()]])->assertCreated();
        $this->get($url.'/photos/1')->assertNotFound();
        $this->get($url.'/photos/2')->assertOk();
        $trail = app(TrailStorage::class)->read(basename($url));
        self::assertSame('private', $trail['visibility']);
        self::assertSame([0, 2], array_keys($trail['photos']));
    }

    public function test_owner_can_add_a_photo_after_deleting_every_photo(): void
    {
        $owner = User::create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $this->actingAs($owner)->withSession([RequireHuman::SESSION_KEY => true]);
        $url = $this->postJson('/trails', ['photos' => [$this->photo()]])->assertCreated()->json('url');
        $this->delete($url.'/photos/0')->assertRedirect();
        $this->get($url)->assertOk();
        $this->get($url.'/photos/add')->assertOk();
        $this->postJson($url.'/photos', ['photos' => [$this->photo()]])->assertCreated()->assertJsonPath('url', $url);

        $this->get($url.'/photos/0')->assertNotFound();
        $this->get($url.'/photos/1')->assertOk();
        $this->get($url.'/photos/1/preview/small')->assertOk();
        $trail = app(TrailStorage::class)->read(basename($url));
        self::assertSame([1], array_keys($trail['photos']));
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', file_get_contents(__DIR__.'/../Fixtures/gps-time.png'));
    }
}
