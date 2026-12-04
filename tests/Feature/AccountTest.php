<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireHuman;
use App\TrailStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

final class AccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession([RequireHuman::SESSION_KEY => true]);
    }

    public function test_email_confirmation_is_single_use_and_claims_only_current_visitors_unexpired_trails(): void
    {
        $trails = app(TrailStorage::class);
        foreach (['aLive1' => ['mine', time()], 'oTher1' => ['theirs', time()], 'oLd012' => ['mine', time() - TrailStorage::GUEST_LIFETIME]] as $code => [$visitor, $created]) {
            mkdir($trails->directory($code), 0700, true);
            $trails->save($code, ['owner' => $visitor, 'createdAt' => $created, 'photos' => []]);
        }

        $this->post('/sign-in/email', ['email' => 'Traveler@example.test'])->assertRedirect();
        $message = Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage();
        self::assertMatchesRegularExpression('#/sign-in/confirm/[a-f0-9]{64}#', $message->getTextBody());
        preg_match('#/sign-in/confirm/([a-f0-9]{64})#', $message->getTextBody(), $matches);
        $url = $matches[0];
        $hash = hash('sha256', $matches[1]);
        $this->assertDatabaseHas('email_links', ['token' => $hash, 'email' => 'traveler@example.test']);
        $this->assertDatabaseMissing('email_links', ['token' => $matches[1]]);

        $this->get($url)->assertOk()->assertSee('traveler@example.test')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertGuest();
        $this->withCookie('tracks_visitor', 'mine')->post($url)->assertRedirect('/account/trails');
        $this->assertAuthenticated();
        self::assertSame(Auth::id(), $trails->read('aLive1')['userId']);
        self::assertArrayNotHasKey('userId', $trails->read('oTher1'));
        self::assertArrayNotHasKey('userId', $trails->read('oLd012'));
        $this->assertDatabaseMissing('email_links', ['token' => $hash]);

        $this->post('/sign-out')->assertRedirect('/');
        $this->withSession([RequireHuman::SESSION_KEY => true])->post($url)->assertRedirect('/sign-in');
        $this->assertGuest();
    }

    public function test_expired_email_token_never_authenticates(): void
    {
        $token = str_repeat('a', 64);
        DB::table('email_links')->insert([
            'token' => hash('sha256', $token), 'email' => 'expired@example.test', 'expires_at' => time(),
        ]);
        $this->post('/sign-in/confirm/'.$token)->assertRedirect('/sign-in');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'expired@example.test']);
    }

    public function test_google_callback_accepts_a_verified_identity(): void
    {
        $this->mockGoogle(true);
        $this->get('/sign-in/google/callback')->assertRedirect('/account/trails');
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'demo@gmail.com', 'google_subject' => '123456']);
    }

    public function test_google_callback_rejects_an_unverified_identity(): void
    {
        $this->mockGoogle(false);
        $this->get('/sign-in/google/callback')->assertRedirect('/sign-in');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'demo@gmail.com']);
    }

    public function test_opening_an_email_link_from_another_browser_does_not_claim_its_guest_photos(): void
    {
        $trails = app(TrailStorage::class);
        mkdir($trails->directory('Guest1'), 0700, true);
        $trails->save('Guest1', ['owner' => 'visitor', 'createdAt' => time(), 'photos' => []]);
        $token = str_repeat('b', 64);
        DB::table('email_links')->insert([
            'token' => hash('sha256', $token), 'email' => 'second@example.test', 'expires_at' => time() + 120,
        ]);
        $this->withCookie('tracks_visitor', 'visitor')->post('/sign-in/confirm/'.$token)->assertRedirect('/account/trails');
        $this->assertAuthenticated();
        self::assertArrayNotHasKey('userId', $trails->read('Guest1'));
    }

    public function test_google_subject_conflict_does_not_sign_in_or_replace_an_existing_link(): void
    {
        $user = \App\Models\User::create(['email' => 'demo@gmail.com', 'email_verified_at' => now()]);
        $user->forceFill(['google_subject' => 'existing'])->save();
        $this->mockGoogle(true);
        $this->get('/sign-in/google/callback')->assertRedirect('/sign-in');
        $this->assertGuest();
        self::assertSame('existing', $user->fresh()->google_subject);
    }

    private function mockGoogle(bool $verified): void
    {
        $identity = (new GoogleUser())->setRaw(['email_verified' => $verified])
            ->map(['id' => '123456', 'email' => 'demo@gmail.com']);
        $provider = $this->createMock(Provider::class);
        $provider->expects(self::once())->method('user')->willReturn($identity);
        $factory = $this->createMock(Factory::class);
        $factory->expects(self::once())->method('driver')->with('google')->willReturn($provider);
        Socialite::swap($factory);
    }
}
