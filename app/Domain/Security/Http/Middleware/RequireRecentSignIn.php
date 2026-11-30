<?php

namespace App\Domain\Security\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sensitive changes (a payout bank account, and operator money and role actions) need proof that the person at the
 * keyboard is the account holder: a sign-in or a password confirmation within `security.reauth_minutes`
 * (`security.operator_reauth_minutes` for `tutor.recent-auth:operator`). Accounts signed in through InfoDot prove it
 * by signing in again. Alias `tutor.recent-auth` (TutorSecurityServiceProvider). R-47 security S-13; EA audit S-03.
 */
class RequireRecentSignIn
{
    public const SIGNED_IN_AT = 'tutor.signed_in_at';

    public function handle(Request $request, Closure $next, string $scope = 'account'): Response
    {
        $minutes = $scope === 'operator' ? config('security.operator_reauth_minutes', 30) : config('security.reauth_minutes', 15);
        $window = max(1, (int) $minutes) * 60;
        $session = $request->hasSession() ? $request->session() : null;
        $latest = max((int) $session?->get('auth.password_confirmed_at', 0), (int) $session?->get(self::SIGNED_IN_AT, 0));

        if ($latest > 0 && time() - $latest <= $window) {
            return $next($request);
        }

        $message = $scope === 'operator'
            ? 'For your security, sign in again before this operator action. It needs a sign-in within the last '.(int) $minutes.' minutes.'
            : 'For your security, sign in again (or confirm your password) before changing your bank details.';

        if ($request->expectsJson()) {
            return response()->json(['error' => 'reauthentication_required', 'message' => $message], 423);
        }

        return back()->with('error', $message);
    }
}
