<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name).
    // EA-1 (docs/EA_ENTERPRISE_AUDIT.md, EA-C1): this list was empty, so notification delivery, reminders and safeguarding
    // escalation were paused too. The owner confirmed on 2026-11-30 that the three jobs that keep records correct
    // (guardian approvals expire, unpaid holds release, settlement) also keep running.
    'essential' => [
        'comms:deliver',               // retries and quiet-hours holds for email and push notifications
        'comms:reminders',             // lesson and assignment reminders
        'safety:escalate-incidents',   // unacknowledged safeguarding incidents escalate and alert operators
        'safety:expire-approvals',     // guardian approval requests expire instead of staying open
        'tutor:expire-marketplace-holds', // unpaid holds release their seats and slots
        'money:settle',                // settlement of paid bookings
    ],
];
