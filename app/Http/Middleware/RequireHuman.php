<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class RequireHuman
{
    public const SESSION_KEY = 'tracks.human_verified';

    public function handle(Request $request, Closure $next)
    {
        if ($request->session()->get(self::SESSION_KEY) === true) {
            return $next($request);
        }

        $message = 'Complete the human verification and try the action again.';
        if ($request->expectsJson()) {
            return response()->json(['code' => 'human_required', 'message' => $message], 403);
        }
        // Return to the relevant form. Never replay a destructive operation by redirect.
        $route = match ($request->route()->getName()) {
            'trails.store' => 'home',
            'account.activate' => 'account.confirm',
            'account.email', 'account.google', 'account.google.callback' => 'login',
            default => 'account.trails',
        };
        $params = $route === 'account.confirm' ? ['token' => $request->route('token')] : [];
        return redirect()->route($route, $params, 303)->withErrors(['verification' => $message]);
    }
}
