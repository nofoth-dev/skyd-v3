<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Revoke a blocked user's LIVE session. AuthController only checks is_blocked at
 * login, so under long-lived Octane/Redis sessions a user blocked mid-session
 * kept full access until it expired. This re-checks on every authenticated
 * request and logs them straight out the moment the flag flips.
 */
class EnsureNotBlocked
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->is_blocked) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                abort(403, 'This account has been blocked. Contact an administrator.');
            }

            return redirect('/login')->withErrors([
                'email' => 'This account has been blocked. Contact an administrator.',
            ]);
        }

        return $next($request);
    }
}
