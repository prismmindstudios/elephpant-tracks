<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireHuman;
use App\Models\User;
use App\TrailStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class HumanCheckTest extends TestCase
{
    use RefreshDatabase;

    private const VERIFY = 'https://www.google.com/recaptcha/api/siteverify';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.recaptcha' => [
            'site_key' => 'browser-key', 'secret' => 'server-only', 'hostnames' => ['localhost'],
        ]]);
        Http::preventStrayRequests();
    }

    public function test_shared_links_originals_and_previews_are_open_in_a_fresh_session(): void
    {
        $dir = storage_path('app/trails/ShAre1');
        mkdir($dir, 0700, true);
        copy(__DIR__.'/../Fixtures/rotated.jpg', "$dir/0.image");
        app(TrailStorage::class)->save('ShAre1', ['owner' => 'creator', 'visibility' => 'public', 'createdAt' => time(),
            'photos' => [['index' => 0, 'name' => 'photo.jpg', 'mime' => 'image/jpeg', 'lat' => null, 'lng' => null]]]);

        $this->get('/trails/ShAre1')->assertOk()->assertDontSee('human-check.js')->assertDontSee('recaptcha/api.js');
        foreach (['', '/preview/small', '/preview/map'] as $suffix) {
            $this->get('/trails/ShAre1/photos/0'.$suffix)->assertOk()->assertSessionMissing(RequireHuman::SESSION_KEY);
        }
        $this->get('/')->assertOk()->assertDontSee('www.google.com/recaptcha');
        $this->get('/sign-in')->assertOk()->assertDontSee('www.google.com/recaptcha');
        $this->get('/human-check')->assertOk()->assertSee('browser-key')->assertDontSee('server-only');
        Http::assertNothingSent();
    }

    public function test_unverified_requests_stop_before_upload_email_activation_google_and_account_changes(): void
    {
        $token = str_repeat('a', 64);
        DB::table('email_links')->insert(['token' => hash('sha256', $token), 'email' => 'new@example.test', 'expires_at' => time() + 60]);
        $this->postJson('/trails', ['human_verified' => true])->assertForbidden()->assertJsonPath('code', 'human_required');
        self::assertDirectoryDoesNotExist(storage_path('app/trails'));
        $this->postJson('/sign-in/email', ['email' => 'other@example.test'])->assertForbidden();
        $this->get('/sign-in/confirm/'.$token)->assertOk()->assertDontSee('recaptcha/api.js');
        $this->postJson('/sign-in/confirm/'.$token)->assertForbidden();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('email_links', 1);
        $this->getJson('/sign-in/google')->assertForbidden();
        $this->getJson('/sign-in/google/callback')->assertForbidden();

        $owner = User::create(['email' => 'owner@example.test', 'email_verified_at' => now()]);
        $this->actingAs($owner);
        $this->get('/account/trails')->assertOk()->assertDontSee('recaptcha/api.js');
        $this->patchJson('/trails/Own123/visibility', ['visibility' => 'public'])->assertForbidden();
        $this->deleteJson('/trails/Own123/photos/0')->assertForbidden();
        $this->deleteJson('/trails/Own123')->assertForbidden();
        $this->deleteJson('/account', ['confirmation' => 'DELETE'])->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
        Http::assertNothingSent();
    }

    public function test_one_server_verification_allows_upload_activation_and_deletion_until_session_ends(): void
    {
        Http::fake([self::VERIFY => Http::response(['success' => true, 'hostname' => 'localhost'])]);
        $this->post('/human-check', ['g-recaptcha-response' => 'one-time-token'])
            ->assertRedirect('/human-check')->assertSessionHas(RequireHuman::SESSION_KEY, true);
        Http::assertSent(fn (Request $request) => $request->url() === self::VERIFY && $request->method() === 'POST'
            && $request['secret'] === 'server-only' && $request['response'] === 'one-time-token');
        $this->get('/human-check')->assertOk()->assertDontSee('recaptcha/api.js');
        $this->post('/human-check')->assertOk();
        $file = UploadedFile::fake()->createWithContent('photo.png', file_get_contents(__DIR__.'/../Fixtures/gps-time.png'));
        $this->postJson('/trails', ['photos' => [$file]])->assertCreated();
        $this->post('/sign-in/email', ['email' => 'owner@example.test'])->assertRedirect();
        $token = str_repeat('c', 64);
        DB::table('email_links')->insert(['token' => hash('sha256', $token), 'email' => 'owner@example.test', 'expires_at' => time() + 60]);
        $this->post('/sign-in/confirm/'.$token)->assertRedirect('/account/trails')->assertSessionHas(RequireHuman::SESSION_KEY, true);
        $this->delete('/account', ['confirmation' => 'DELETE'])->assertRedirect('/')->assertSessionMissing(RequireHuman::SESSION_KEY);
        $this->postJson('/trails')->assertForbidden();
        Http::assertSentCount(1);
    }

    #[DataProvider('denials')]
    public function test_failed_provider_results_leave_the_session_unverified(array $body, int $httpStatus, int $expected): void
    {
        Http::fake([self::VERIFY => Http::response($body, $httpStatus)]);
        $this->post('/human-check', ['g-recaptcha-response' => 'token'])->assertStatus($expected)
            ->assertSessionMissing(RequireHuman::SESSION_KEY)->assertDontSee('server-only');
        $this->postJson('/trails')->assertForbidden();
    }

    public static function denials(): array
    {
        return [
            'expired or replayed' => [['success' => false, 'error-codes' => ['timeout-or-duplicate']], 200, 422],
            'missing hostname' => [['success' => true], 200, 403],
            'wrong hostname' => [['success' => true, 'hostname' => 'another.example'], 200, 403],
            'bad secret' => [['success' => false, 'error-codes' => ['invalid-input-secret']], 200, 503],
            'unexpected JSON' => [[], 200, 503],
            'provider offline' => [[], 502, 503],
        ];
    }

    public function test_missing_or_invalid_local_configuration_and_missing_token_fail_closed(): void
    {
        $this->post('/human-check')->assertUnprocessable()->assertSessionMissing(RequireHuman::SESSION_KEY);
        config(['services.recaptcha.secret' => '']);
        $this->get('/human-check')->assertStatus(503)->assertDontSee('recaptcha/api.js');
        $this->post('/human-check', ['g-recaptcha-response' => 'token'])->assertStatus(503)->assertSessionMissing(RequireHuman::SESSION_KEY);
        $this->postJson('/trails')->assertForbidden();
        Http::assertNothingSent();
    }
}
