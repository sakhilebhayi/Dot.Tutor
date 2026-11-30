<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * At most six "forgot password" requests a minute from one address (EA audit S-04), on top of the password broker's
 * one-link-a-minute rule per email. A web-group middleware rather than a route middleware because Fortify registers
 * its routes after this app's route files load.
 */
class ThrottlePasswordResetLink
{
    public const PER_MINUTE = 6;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('post') && $request->routeIs('password.email')) {
            $key = 'password-reset-link|'.$request->ip();

            if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
                abort(429, 'Too many requests. Try again in a minute.');
            }

            RateLimiter::hit($key, 60);
        }

        return $next($request);
    }
}
