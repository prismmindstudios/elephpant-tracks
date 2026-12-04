<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\TrailStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Facades\Socialite;

final class AccountController
{
    public function signIn()
    {
        return view('sign-in');
    }

    public function email(Request $request)
    {
        $email = strtolower($request->validate(['email' => 'required|email:rfc|max:254'])['email']);
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        DB::table('email_links')->insert([
            'token' => $hash, 'email' => $email, 'expires_at' => now()->addMinutes(30)->timestamp,
        ]);
        $link = rtrim(config('app.url'), '/').route('account.confirm', $token, false);
        try {
            Mail::raw("Open this link to activate or sign in to ElePHPant Tracks. It expires in 30 minutes.\n\n$link", function ($message) use ($email): void {
                $message->to($email)->subject('Your ElePHPant Tracks sign-in link');
            });
        } catch (\Throwable $error) {
            DB::table('email_links')->where('token', $hash)->delete();
            report($error);
            return back()->withErrors(['email' => 'The sign-in email could not be sent. Please try again later.']);
        }
        $request->session()->put('tracks.claim_token', $hash);
        return back()->with('status', 'Check your email for a sign-in link.');
    }

    public function confirm(string $token)
    {
        $email = DB::table('email_links')->where('token', hash('sha256', $token))
            ->where('expires_at', '>', time())->value('email');
        if ($email === null) {
            return redirect()->route('login')->withErrors(['email' => 'This sign-in link expired or was already used. Request a new one.']);
        }
        return response()->view('confirm-account', ['token' => $token, 'email' => $email])
            ->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    public function activate(Request $request, string $token, TrailStorage $trails)
    {
        $query = DB::table('email_links')->where('token', hash('sha256', $token));
        $email = (clone $query)->where('expires_at', '>', time())->value('email');
        if ($email === null || $query->where('expires_at', '>', time())->delete() !== 1) {
            return redirect()->route('login')->withErrors(['email' => 'This sign-in link expired or was already used. Request a new one.']);
        }
        $user = User::firstOrCreate(['email' => $email], ['email_verified_at' => now()]);
        $canClaim = $request->session()->pull('tracks.claim_token') === hash('sha256', $token);
        return $this->complete($request, $user, $trails, $canClaim);
    }

    public function google()
    {
        abort_unless(config('services.google.client_id') && config('services.google.client_secret')
            && config('services.google.redirect'), 404);
        return Socialite::driver('google')->redirect();
    }

    public function googleCallback(Request $request, TrailStorage $trails)
    {
        try {
            $identity = Socialite::driver('google')->user();
        } catch (\Exception) {
            return redirect()->route('login')->withErrors(['email' => 'Google sign-in could not be completed. Please try again.']);
        }
        $email = $identity->getEmail();
        $raw = $identity->getRaw();
        $subject = $identity->getId();
        if (!$subject || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || ($raw['email_verified'] ?? $raw['verified_email'] ?? null) !== true) {
            return redirect()->route('login')->withErrors(['email' => 'Google did not provide a verified email address.']);
        }
        $linked = User::where('google_subject', $subject)->first();
        if ($linked) {
            return $this->complete($request, $linked, $trails);
        }

        $email = strtolower($email);
        $authoritative = str_ends_with($email, '@gmail.com') || !empty($raw['hd']);
        if (!$authoritative && $request->user()?->email !== $email) {
            return redirect()->route('login')->withErrors([
                'email' => 'For this Google address, verify your email first, then connect Google from My trails.',
            ]);
        }
        $user = User::firstOrCreate(['email' => $email], ['email_verified_at' => now()]);
        User::whereKey($user->id)->whereNull('google_subject')->update(['google_subject' => $subject]);
        // A concurrent callback may have assigned this email to a different subject.
        if ($user->refresh()->google_subject !== (string) $subject) {
            return redirect()->route('login')->withErrors(['email' => 'This email is already linked to another Google account.']);
        }
        return $this->complete($request, $user, $trails);
    }

    private function complete(Request $request, User $user, TrailStorage $trails, bool $claim = true)
    {
        if ($claim) {
            $trails->withAccount($user->id, fn () => $trails->claim($request->cookie('tracks_visitor'), $user->id));
        }
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('account.trails');
    }

    public function dashboard(Request $request, TrailStorage $trails)
    {
        return response()->view('account-trails', ['saved' => $trails->ownedBy($request->user()->id)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('home');
    }

    public function delete(Request $request, TrailStorage $trails)
    {
        $request->validate(['confirmation' => 'required|in:DELETE']);
        $user = $request->user();
        $trails->withAccount($user->id, function () use ($trails, $user): void {
            $trails->deleteOwnedTrails($user->id);
            DB::transaction(function () use ($user): void {
                DB::table('email_links')->where('email', $user->email)->delete();
                $user->delete();
            });
        });

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('home')->with('status', 'Your account and trails were deleted.')
            ->withCookie(Cookie::forget('tracks_last'))
            ->withCookie(Cookie::forget('tracks_visitor'));
    }
}
