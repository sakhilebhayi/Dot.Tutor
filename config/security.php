<?php

return [
    /*
    | Strict-Transport-Security max-age in seconds, sent on HTTPS responses only. 0 turns it off. Subdomains are deliberately not included
    | (no includeSubDomains, no preload): the other Dot platforms sit on neighbouring subdomains and set their own.
    */
    'hsts_seconds' => (int) env('SECURITY_HSTS_SECONDS', 15552000),   // 180 days

    /*
    | The Content-Security-Policy is ENFORCED (R-47 security D-1514): nonce scripts, no third-party hosts. true sends the
    | same policy report-only (an escape hatch while a broken page is fixed; reports go to /csp-report).
    */
    'csp_report_only' => (bool) env('SECURITY_CSP_REPORT_ONLY', false),

    /*
    | Minutes a sign-in (or a password confirmation) counts as recent for sensitive changes such as payout bank details
    | (R-47 security S-13).
    */
    'reauth_minutes' => (int) env('SECURITY_REAUTH_MINUTES', 15),

    /*
    | Minutes a sign-in counts as recent for operator money and role actions: refunds, credits, payouts, commission,
    | coupons, gifts, disputes, ops-team roles and restricting users (EA audit S-03). Operators sign in through InfoDot.
    */
    'operator_reauth_minutes' => (int) env('SECURITY_OPERATOR_REAUTH_MINUTES', 30),

    /*
    | Hours a changed payout bank account waits before payouts go to it; the tutor is emailed at once (S-13).
    */
    'payout_account_hold_hours' => (int) env('SECURITY_PAYOUT_ACCOUNT_HOLD_HOURS', 72),

    /*
    | Hosts this app answers to (EA audit S-02). Any other Host header is refused with 400, so reset links and other
    | absolute URLs can never be built for a host an attacker chose. The APP_URL host is always trusted; add aliases
    | (comma separated) in TRUSTED_HOSTS. Not applied in local or testing environments (Laravel's TrustHosts).
    */
    'trusted_hosts' => array_values(array_unique(array_filter(array_map('trim', array_merge(
        [(string) parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)],
        explode(',', (string) env('TRUSTED_HOSTS', '')),
    ))))),
];
