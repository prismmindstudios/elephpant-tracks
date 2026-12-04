<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireHuman;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

final class HumanCheckController
{
    public function show(Request $request)
    {
        return $this->page($request);
    }

    public function verify(Request $request)
    {
        if ($request->session()->get(RequireHuman::SESSION_KEY) === true) {
            return $this->page($request);
        }
        if (!$this->configured()) {
            return $this->page($request);
        }
        $token = $request->post('g-recaptcha-response');
        if (!is_string($token) || trim($token) === '' || strlen($token) > 8192) {
            return $this->page($request, 'Please complete the checkbox to continue.', 422);
        }

        try {
            $result = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)
                ->post('https://www.google.com/recaptcha/api/siteverify', [
                    'secret' => config('services.recaptcha.secret'),
                    'response' => $token,
                ]);
        } catch (ConnectionException) {
            return $this->unavailable($request);
        }
        if (!$result->successful() || !is_bool($result->json('success'))) {
            return $this->unavailable($request);
        }
        if ($result->json('success') !== true) {
            $errors = $result->json('error-codes');
            if (is_array($errors) && array_intersect($errors, ['invalid-input-secret', 'missing-input-secret'])) {
                return $this->unavailable($request);
            }
            return $this->page($request, 'The check expired or was unsuccessful. Please try again.', 422);
        }

        $hostname = $result->json('hostname');
        if (!is_string($hostname) || !in_array(strtolower($hostname), config('services.recaptcha.hostnames'), true)) {
            return $this->page($request, 'Verification could not be confirmed for this site.', 403);
        }

        $request->session()->put(RequireHuman::SESSION_KEY, true);
        return redirect()->route('human.show', [], 303)->header('Cache-Control', 'private, no-store');
    }

    private function configured(): bool
    {
        return filled(config('services.recaptcha.site_key')) && filled(config('services.recaptcha.secret'))
            && !empty(config('services.recaptcha.hostnames'));
    }

    private function unavailable(Request $request)
    {
        return $this->page($request, 'The verification service is unavailable. Please try again shortly.', 503);
    }

    private function page(Request $request, ?string $message = null, int $status = 200)
    {
        $verified = $request->session()->get(RequireHuman::SESSION_KEY) === true;
        $ready = $this->configured();
        if (!$verified && !$ready) {
            $message = 'Human verification is not configured for this site yet.';
            $status = 503;
        }
        return response()->view('human-check', [
            'verified' => $verified, 'ready' => $ready, 'message' => $message,
        ], $status)->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'private, no-store');
    }
}
