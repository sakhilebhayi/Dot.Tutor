# Dot.Tutor enterprise readiness audit — EA-0 baseline and remediation plan

Brief: `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26; reusable across Dot platforms; first run InfoDot R-72).
Requested by the owner on 2026-11-30, after the past-paper library went live.
Audited: `main` at `d193e73`. Production runs `b1c13c7`, deployed 2026-11-30 12:46 UTC; the only difference is #42, which adds a
workflow and no app code.
Method:
- Four read-only audits ran in parallel: security and tenancy; email and notifications; performance, database and code
  quality; operations, CI and functional integrity.
- The R-47 accessibility harness (`scripts/a11y`) was re-run against a demo database (every `Demo*` seeder plus two
  indexed DBE sittings).
- The live site was checked directly from a normal client.
- Every Critical and High finding was spot-checked against the code before it was recorded.

Nothing was changed in production and no real data was touched. Structure copied from InfoDot's `R72_ENTERPRISE_AUDIT.md`; the
findings are Dot.Tutor's own.

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 698 routes (662 app), 105 controllers, 127 models, 15 domains, 47 migrations, 315 views, 60.6k lines of PHP | `route:list`, file counts |
| Tests | 1,331 tests, 16,721 assertions, 130 s on SQLite. One run: 1,324 pass, 7 skipped. Another: 1 order-dependent failure (`MessagingTest` attachment) | `php artisan test` (two runs) |
| CI on `main` | Last 40 runs: 0 failed (19 CI successes, 2 cancelled by concurrency, 15/15 deploys green). Jobs: PHPUnit on SQLite and Postgres 16, upgrade rehearsal, JS build, signed-in smoke | `gh run list` |
| Merge gate | **None.** Branch protection has no required checks and no required reviews; only the deploy calls CI | `gh api …/branches/main/protection` |
| Static analysis | PHPStan level 5: **469 errors**, no baseline, not run in CI | `vendor/bin/phpstan analyse` |
| Dependencies | `composer audit`: 16 advisories in 7 packages (symfony http-foundation ×5, routing ×3, http-kernel ×2, mailer ×2, mime, yaml, laravel/framework). `npm audit`: 2 critical and 3 high, all dev/build-only | `composer audit`, `npm audit` |
| Query counts (signed-in learner) | `/learn` 36–39, `/learning/library` 16, `/learning/past-papers` 21, `/ops` 68, **`/find-a-tutor` 95 with 5 tutors, 290 with 25** | `DB::listen` measurement |
| Accessibility (axe, 928 page states, every role, 390/768/1440, light and dark) | 838 states with a serious violation: 834 of them are one shared header button. 0 with horizontal scroll, 72 with small targets. Keyboard: all six journeys pass. Reduced motion: 22/22 | `scripts/a11y/{sweep,keyboard,motion}.mjs` |
| Live site | TLS (Let's Encrypt, valid to 2027-02-26), http→https 301, nonce CSP enforced, HSTS 180 days, nosniff, SAMEORIGIN, COOP, Permissions-Policy, session cookie Secure/HttpOnly/Lax, branded 404/419/405 with no leakage. `/` TTFB 1.1–1.3 s. **`security.txt` 404** | `curl` |
| Backups | Host tool backup and verify OK today: sqlite, 146 tables, integrity ok. Tutor's own nightly backup paused (essential-only cron) | InfoDot `backups.yml` runs 46421599812, 46421718602 |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **7.0** | Authorisation held on every high-risk route traced (about 25 spot-checked across money, guardians, messages, classroom and files). The route-authorisation map test exists. OIDC with PKCE, webhook HMAC with re-verification, upload sniffing and parameterised raw SQL are sound. Lost on Markdown link injection in mail (E-02), 16 unpatched advisories including a Host-header URL generation flaw with no trusted-hosts list (S-01, S-02), and no step-up on operator money and role writes (S-03). |
| Functional correctness and regression stability | 15% | **6.5** | Every route resolves, every core seam has a real adapter, the suite is deep on two engines. Lost because, with cron paused, holds never release, guardian approvals never expire and reminders never send (EA-C1). Also: no merge gate (C-01), browser E2E off CI, one order-dependent test, paid journeys never run end to end in production. |
| UX/UI quality and usability | 15% | **7.0** (partially verified) | R-47 design system and screens; the past-papers screen was checked at 375 and desktop in both themes today. Not yet a fresh rendered pass of every signed-in screen at three widths. Tutors have no Messages nav item (F-01). |
| Accessibility | 10% | **6.5** | The harness is excellent and overflow is 0, but R-47's "0 serious" has regressed: the shared `dot-ui` account button fails WCAG 2.5.3 on 140 pages. Also `/ops` has 72 prohibited-ARIA nodes, the young step misses AAA contrast on 12 pages, and 12 pages have small targets or duplicate landmarks. No real screen-reader session. |
| Email and notification reliability | 10% | **6.0** | The delivery ledger is close to enterprise grade (idempotent, honest outcomes, minor-aware routing, preferences, quiet hours, 75 tests). Lost on the paused delivery, retry, reminder and escalation jobs (EA-C1), Markdown injection (E-02), the guardian-approval email sent synchronously inside the booking transaction (E-03), and no alert on failed deliveries (E-05). |
| Performance and scalability | 10% | **6.5** | Statement-budget tests exist and most pages are flat at 13–40 statements. Pagination is in SQL and the build is 304 KB. Lost on the find-a-tutor N+1 (P-01), production SQLite with no proven WAL while sessions, cache and queue share the file (P-02, P-03), discovery loading every tutor (P-04), and 122 foreign keys with no index (P-06). |
| Code quality and architecture | 10% | **6.0** | Consistent domains, contracts and seams, a large green suite. Lost on PHPStan being nominal (469 errors, some real type bugs), 204 inline validations against 1 FormRequest, scattered authorisation, and 900+ line classes on the booking path. |
| Infrastructure and operational reliability | 10% | **5.5** | The deploy is careful: restore points before any change, preflight, crontab lock, thorough smoke, no tracked runtime files. Lost on nobody being alerted (no error tracker, no verified uptime monitor or cron alert, O-02), SQLite on a shared host, Tutor's own backups paused, and manual recovery after a failed deploy. |
| **Weighted total** | 100% | **6.5 / 10** | |

One Critical issue was found (EA-C1). Under the brief's rule, no high overall score may stand while it is open.

## 3. Findings register

Severity per the brief. "Owner" = needs the owner's access, credentials, host settings, money or a decision.

### Critical
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| EA-C1 | **Critical** | Essential-only cron pauses **all 14** of Tutor's scheduled jobs, including the email and notification jobs the owner's 2026-11-27 order keeps running. Tutor's `essential` list is empty, so nothing matches. **Effects:** a failed email is never retried (`comms:deliver`); lesson and assignment reminders never send (`comms:reminders`); unacknowledged safeguarding incidents about minors never escalate to operators (`safety:escalate-incidents`). The non-mail jobs also stop: guardian approvals never expire, unpaid marketplace holds never release, settlement never runs. | `config/dot_cron.php` `'essential' => []`; `php artisan dot:cron-status` shows all PAUSED. Production `.env` not readable from here (the default is essential-only). |

### Security and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-02 | High | User-written titles and names go into Markdown mail through `{{ }}`, which escapes HTML but not Markdown. A rendered `[Verify your account](https://evil.example)` became a live link in mail from InfoDot's domain, sent to teens and guardians | `resources/views/comms/mail/notification.blade.php:2,4`; `CommunityNotifications.php:45,149`; `LearningNotifications.php:78,102,127` |
| S-01 | Medium | 16 composer advisories, including symfony/http-foundation CVE-2026-135802 (generated URLs follow a client-chosen host) and CVE-2026-135801 (path-rule bypass, relevant to the cPanel deny file), mailer `require_tls` bypass and mime header injection | `composer audit` |
| S-02 | Medium | No trusted-hosts list and no forced root URL: reset links and other absolute URLs are built from the Host header | `bootstrap/app.php:19-26` |
| S-03 | Medium | No step-up re-authentication on operator writes: granting ops roles, payouts, refunds, credits, restricting users. `tutor.recent-auth` is on 4 routes only | `routes/tutor/money.php:61-82`; `RoleAdministration::setRoles` |
| S-04 | Low | `/forgot-password` says when an email is unknown and has no route throttle (reachable only while SSO is off or in break-glass) | Fortify routes; no `lang/en/passwords.php` |
| S-05 | Low | Login limiter keyed on email+IP only: no per-IP cap against spraying | `FortifyServiceProvider.php:43-47` |
| S-06 | Low | `/auth/ecosystem` login-CSRF guard falls back to `Sec-Fetch-Site: same-site` and, with `redeem_url` unset, to any sibling `*.infodot.co.za` app | `EcosystemAuthController.php:53-77` |
| S-07 | Low | npm: 2 critical and 3 high in build-only devDependencies (concurrently, shell-quote, vite, nanoid, source-map-js) | `npm audit` |
| S-08 | Low | `SESSION_ENCRYPT` off: database sessions in SQLite hold the InfoDot `id_token` in plaintext | `config/session.php:50` |
| S-09 | Low | CSP keeps `style-src 'unsafe-inline'` and `'unsafe-eval'` on Livewire pages (documented trade-off); HSTS 180 days without `includeSubDomains` | `SecurityHeaders.php:66-68`; live headers |
| O-05 | Low | `/.well-known/security.txt` is 404 on Tutor (R-21/R-22 claimed it fleet-wide) | `curl` |
| E-09 | Low | `GuardianInvited` sends the learner's full name to whatever unverified address the learner types | `Guardians.php:70` |

Verified sound:
- **SSO:** PKCE S256, single-use state, nonce compared with `hash_equals`, RS256 with iss/aud/azp/iat/exp checks, verified email, deep links cleaned twice, POST-only logout with back-channel jti replay protection.
- **Ecosystem token:** in the POST body only, single-use, session regenerated.
- **Authorisation:** about 25 high-risk parameterised actions were traced and every one is scoped by relation, helper, Gate or service. Operator routes are behind `operator` with per-route roles; `RouteAuthorizationMapTest`.
- **Guardian invitations:** hashed, adult and verified-email checks.
- **Injection and XSS:** no mass assignment or `unserialize`; Markdown rendered with `html_input=strip`.
- **Uploads:** sniffed from the bytes, EXIF stripped, private disk.
- **Paystack webhook:** HMAC-SHA512 on the raw body with re-verification.
- **Secrets and debug:** none committed; the deploy forces `APP_DEBUG=false`.
- **Privacy:** account closure, data export and audit records exist.

### Functional correctness and CI
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| C-01 | High | CI does not gate merges: no required status checks or reviews on `main` | branch protection API |
| C-02 | Medium | PHPStan level 5 shows 469 errors with no baseline and no CI step. Some are real: `+` on `string\|null` in `AiGateway.php:134,160`; offsets on `string\|null` in `NeedAssistant.php:67-69` and `AiInteraction.php:111-113` | `phpstan analyse` |
| C-03 | Medium | No dependency audit gate (`npm ci --no-audit`, no `composer audit`, no Dependabot) | `ci.yml` |
| C-04 | Medium | Browser E2E (Playwright walkthroughs) and the a11y harness run only on a developer machine | `ci.yml` header |
| C-05 | Low | `MessagingTest::test_attachments_are_sniffed_stored_privately…` fails depending on run order | full-suite run |
| F-01 | Low | Tutors get no Messages nav item: `tutor_nav.php:71` names only `messages.index`, which does not exist | `ShellNavigation.php:53` |
| F-02 | Low | Two leftover Jetstream views reference unregistered routes (`api-tokens.index`, `verification.send`); nothing renders them today | `navigation-menu.blade.php`, `auth/verify-email.blade.php` |
| F-04 | Medium (Owner) | R-47 owner steps still open, so payments are inert: Postgres (3), SMTP (9), Paystack keys (10–11), admin plus two safeguarding officers (7), AI/TURN/VAPID (14–16), monitoring and restore drill (17), legal and POPIA reviews (19–23), end-to-end journey (24) | `docs/R47_REPORT.md` §29 |

Verified sound:
- All 659 controller actions resolve.
- Every route name used in Blade, code and config exists, apart from F-01 and F-02.
- Every Learning and Marketplace port has a real adapter (the only runtime Null is the AI summary drafter, labelled on the page).
- Upgrade rehearsal on a populated pre-R-47 database.

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-03 | High | `GuardianApprovalRequested` is sent by synchronous SMTP inside the booking `DB::transaction`, with SMTP `timeout` null. An SMTP failure rolls back the minor's booking and returns 500; a slow SMTP holds locks; a rollback after the send emails a guardian about an approval that does not exist | `DatabaseGuardianApprovals.php:71`; `BookingFlow.php:75,138,300,358,375,406`; `config/mail.php` |
| E-04 | Medium | `GuardianInvited`, `GuardianAdded`, `PayoutAccountChanged` and `SsoClaimCodeMail` are sent in the request with no retry | `Guardians.php:70,160`; `Payouts.php:73`; `TutorProvisioner.php:90` |
| E-05 | Medium | No alert or operator view for failed or stuck deliveries. `DeliverNotifications` has `$tries=1`; preflight counts only `failed_jobs` | `DeliverNotifications.php:19`; `TutorPreflight.php:644` |
| E-06 | Medium | No retention for `notifications`; `comms:prune` covers deliveries only (and is paused) | `PruneCommand.php:19-22` |
| E-07 | Low | `PayoutAccountChanged` is email-only: no in-app record and no delivery row | `PayoutAccountChanged.php:16` |
| E-08 | Low | No `List-Unsubscribe` header; the footer settings link needs sign-in (nothing sends marketing today) | `notification.blade.php:21` |
| E-10 | Low | No test asserts the rendered `CommsMail` body, its escaping, or `GuardianAdded`/`GuardianInvited` content | `tests/Feature/Comms` |

Verified sound:
- **Ledger:** in-app first, one delivery row per event, person and channel (insertOrIgnore); compare-and-swap claims with a lease; backoff 60/300/900/3600 s up to 5 attempts.
- **Coverage:** bookings, payments, refunds, payouts, guardian approvals, safeguarding alerts, tutor decisions and verification are all covered.
- **Minors:** a minor's first name only to tutors; in-app only for children; marketing refused.
- **Preferences:** mandatory categories locked.
- **Inbox:** owner-scoped; `private, no-store`.
- **Honest outcomes:** the `log` mailer is recorded as skipped, not sent.

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | High | N+1 on find-a-tutor. The per-row `view_contact` check runs about 10 statements per tutor: 95 statements with 5 tutors, 290 with 25, on the production SQLite | `FindComposer.php:118` → `ContactPrivacy::profileText` |
| P-02 | High (Owner to confirm) | SQLite WAL and IMMEDIATE transactions are opt-in by env and not checked by preflight; production is not shown to run WAL | `config/database.php:46-49`; `TutorPreflight.php:400` |
| P-03 | High | Cache, sessions and queue all default to the `database` driver: every request's session write competes for SQLite's single writer lock | `config/cache.php:18`, `session.php:21`, `queue.php:16` |
| P-04 | Medium | Tutor discovery API loads every approved tutor and paginates in PHP | `DiscoveryController.php:59-62` |
| P-05 | Medium | Matching takes at most 300 candidates ordered by `id`: past 300 per subject, newer tutors are never considered | `MatchingService.php:66-75` |
| P-06 | Medium | 122 of 288 foreign keys have no leading index (e.g. `tutor_sessions.subject_id`, `classroom_attendees.user_id`, `money_refunds.payment_id`) | `pragma foreign_key_list`/`index_list` on a fresh migrate |
| P-07 | Low | Reference data (curricula, levels, languages, past-paper facets) is re-queried on every render; 5 `remember` calls in the app | `LearningComposer.php:16-26`; `PastPaperController.php:55-61` |
| P-08 | Low | The same guardian-link and learner-profile lookups run 4 times per learner page | `RoleHome.php:56`, `TutorSearch.php:84`, `GuardianShell.php:68`, `AgeResolver.php:137` |
| P-09 | Low | `/ops` runs 68 separate counts; grouped aggregates would be cheaper | measured |
| O-07 | Low | `/` TTFB 1.1–1.3 s from a normal client | `curl -w` |

Verified sound:
- `busy_timeout` of 5 s.
- Scoped `LearnerContext` memo.
- Matching batch-loads relations, guarded by `ListQueryBudgetTest`.
- Poll budgets are tested.
- Past papers are paginated in SQL with composite indexes.
- 40 `paginate()` sites.
- Build is 304 KB in total.

### Code quality and architecture
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| Q-02 | Medium | 204 inline `validate([...])` calls in 74 files against 1 FormRequest | `grep` |
| Q-03 | Medium | Authorisation spread across 10 policies, 11 Gates and 123 ad-hoc checks, which makes coverage hard to prove | `grep` |
| Q-04 | Medium | Large classes on critical paths: `TutorPreflight` 965 lines, `BookingFlow` 931 (18 public methods), `MatchingService` 660 | `wc` |
| Q-05 | Low | The curricula/levels query is copied in 6 places | `grep "with(['levels'"` |
| Q-06 | Low | Jetstream Teams scaffolding left over, with type errors | `config/jetstream.php:65`; `app/Actions/Jetstream` |

### Accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| A-01 | High | The shared `dot-ui` account button shows initials ("DS") but its accessible name is "Account menu: Name". This fails WCAG 2.5.3 (speech users cannot say what they see) on 140 signed-in pages, 834 of 838 failing states. **It is in the shared `dot-ui` component (checksum-pinned, drift-tested), so the fix belongs upstream and applies to every Dot platform** | `resources/views/components/dot/account-menu.blade.php:45-46` |
| A-02 | Medium | `/ops`: 72 nodes with a prohibited ARIA attribute | sweep |
| A-03 | Medium | Young step (Grades 1–3) misses AAA contrast on 12 pages, a regression from R-47's 0 | sweep, `color-contrast-enhanced` |
| A-04 | Low | Duplicate landmark names on 12 pages; one is `/learning/past-papers` (the header search and the filter form are both an unnamed `role=search`) | sweep, `landmark-unique` |
| A-05 | Low | Targets under 24 px on 12 pages: room breadcrumbs (`a.td-link` 22 px), the past-papers "Filter papers" link (22 px), the ops audit link (18 px) | sweep |
| A-06 | Low | Heading order skips on the legacy Jetstream `/user/profile` | sweep |

Verified sound:
- 0 horizontal overflow across 928 states at 390, 768 and 1440 px in both themes.
- The harness covers every role and age band.

Keyboard and motion (re-run 2026-11-30):
- **Reduced motion:** 22 of 22 checks pass.
- **Keyboard:** pages at 390 and 1440 px plus six journeys, 184 checks. Every journey passed:
  - book a lesson, take a quiz, post in a room, join the classroom;
  - a guardian approving a request and an operator releasing a held post (these two passed on the first run; a second run had no fixture left to act on).
- **Harness drift fixed in this PR:** the booking page now leads with a day picker, so the check Tabs to the first *time* radio. A keyboard-only booking was confirmed by hand (day, then time, then request: lesson created).
- **Sweep coverage:** now includes `/learning/past-papers`.

## 4. Remediation plan

One PR per phase, in the brief's priority order. Each merges on green CI and deploys only on the owner's word, after a verified backup.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1** | Cron: list Tutor's mail and notification jobs as essential (`comms:deliver`, `comms:reminders`, `safety:escalate-incidents`); a test that `dot:cron-status` shows them running. The other paused jobs wait for the owner's decision (below) | EA-C1 |
| **EA-2** | Mail safety: escape Markdown in every user-supplied mail field; send `GuardianApprovalRequested` after commit and queued; queue the other direct mails; SMTP timeout; operator view and alert for failed deliveries; `notifications` retention; rendered-mail tests | E-02, E-03, E-04, E-05, E-06, E-07, E-10 |
| **EA-3** | Security hardening: `composer update` symfony/laravel; trusted hosts and forced root URL; `tutor.recent-auth` on operator money and role writes; generic forgot-password with a throttle; per-IP login limit; tighten the ecosystem guard; `npm audit fix`; encrypted sessions; `security.txt` | S-01 to S-08, O-05, E-09 |
| **EA-4** | CI gates: PHPStan baseline plus CI step (fix the real type bugs first), `composer audit` and `npm audit` steps, Dependabot, fix the order-dependent test. Required checks on `main` need the owner's go-ahead (a repository setting) | C-02, C-03, C-05, C-01 |
| **EA-5** | Performance: batch the find-a-tutor privacy check; discovery pagination in SQL; matching ordered fairly beyond 300; foreign-key index migration; cache reference data; preflight warns when SQLite is not in WAL; sessions and cache off the SQLite file | P-01, P-04 to P-09, P-02/P-03 (code side) |
| **EA-6** | Accessibility: account button fix upstream in `dot-ui` (all platforms) then synced; `/ops` ARIA; young-step AAA contrast; landmark names; 24 px targets; tutor Messages nav; Jetstream leftovers | A-01 to A-06, F-01, F-02 |
| **EA-7** | Code quality on the money and booking path: FormRequests, split `BookingFlow`, one curricula/levels query, policy coverage map | Q-02 to Q-06 |
| **EA-8** | Operations: error tracking and alerting to a person, uptime and cron-heartbeat alerts, restore drill recorded, deploy failure runbook | O-02, O-03, O-04 (with the owner) |
| **EA-9** | Independent re-audit and final scorecard (brief Phase 12) | all |

### Needs the owner (cannot be done from the repository)

- **Host `.env`:** confirm `DOT_CRON_ESSENTIAL_ONLY`, `DB_JOURNAL_MODE=wal`, `DB_TRANSACTION_MODE=IMMEDIATE`, `SESSION_DRIVER`, `CACHE_STORE`, `DOTSSO_ENABLED=true` and `ecosystem.infodot.redeem_url` (P-02, P-03, S-04, S-06).
- **Error tracking:** choose a provider and supply its DSN (for example Sentry), or name where alerts should reach you (O-02).
- **Uptime and heartbeat:** an external uptime monitor on `/up` (R-47 owner step 17).
- **Branch protection:** say whether CI may be made a required check on `main` (C-01).
- **R-47 owner steps still open:** Postgres (3), SMTP (9), Paystack keys (10–11), admin and safeguarding officers (7), AI/TURN/VAPID (14–16), restore drill (17), legal and POPIA reviews (19–23), end-to-end paid journey (24) (F-04).

### Decision for the owner before EA-1

The owner's order keeps email and notification jobs running. Three paused Tutor jobs are not mail jobs but keep data correct:
- `safety:expire-approvals`: guardian approvals expire;
- `tutor:expire-marketplace-holds`: unpaid holds release their seats and slots;
- `money:settle`: settlement.

While they are paused, those records stay open indefinitely. EA-1 can add them to the essential list, or leave them paused as ordered.

## 5. Progress record

| Phase | PR | State | Findings closed |
| --- | --- | --- | --- |
| EA-1 | #44 | Merged and deployed 2026-11-30 (run 46430722367, after backup 46430503209 plus verify 46430601157). Host log at 14:48 shows `comms:deliver` running | EA-C1 |
| EA-2 | this PR | Mail safety. Markdown escaped in the notification mail template and in guardian mail lines. Guardian approval, invitation, guardian-added and payout-account mails are queued after commit. SMTP timeout 15 s (`MAIL_TIMEOUT`). Failed deliveries are written to the error log and show in `tutor:preflight`. `comms:prune` deletes read in-app notifications after the retention period and unread ones after twice it. Guardian invitations name the learner by first name only. Tests: `CommsMailRenderingTest`, `GuardianMailAfterCommitTest`, `DeliveryReliabilityTest` | E-02, E-03, E-04 (except the SSO claim code, kept synchronous because the person is waiting for it on screen and no transaction is open), E-05 (log and preflight; a person is alerted only once EA-8 wires alerts), E-06, E-09, E-10. Still open: E-07, E-08 |

| EA-3 | this PR | Security hardening:
- **S-01:** `composer update` for laravel/framework 13.44 and symfony 8.2; `composer audit` is clean. npm audit fix leaves 2 moderate build-only advisories, which need a breaking `--force`; they move to the EA-4 dependency gate.
- **S-02:** trusted hosts, i.e. the `APP_URL` host plus `TRUSTED_HOSTS`. The live `APP_URL` was checked first: `https://tutor.infodot.co.za`.
- **S-03:** `tutor.recent-auth:operator` (a sign-in within 30 min) on 24 operator writes: money API and screens (refund, release, credits, payouts, batches, commission, coupons, gifts, disputes), ops-team roles, restrict, age, guardian-link revoke.
- **S-04:** forgot-password gives the same reply for unknown and known addresses, plus a per-address throttle of 6 a minute.
- **S-05:** per-address login cap of 20 a minute.
- **S-06:** no `same-site` fallback on `/auth/ecosystem`.
- **S-08:** sessions encrypted by default. The lazy-touch session handler compares decrypted payloads, so polls still write at most once a minute (the perf budget tests pass).
- **O-05:** `/.well-known/security.txt`.

Test: `HardeningEa3Test`. | S-01 (composer), S-02, S-03, S-04, S-05, S-06, S-08, O-05. Open: S-07 (2 moderate), S-09 (accepted trade-off) |

| EA-4 | this PR | CI gates:
- **New CI job, "Static analysis and dependency audit":** PHPStan level 5 against `phpstan-baseline.neon`, so any new error fails; `composer audit --locked`; `npm audit --audit-level=high`.
- **Dependabot:** composer and npm weekly, GitHub Actions monthly; Laravel and Symfony grouped.

**The 469 PHPStan errors, re-examined:** the groups that looked like real bugs are not.
- `binaryOp.invalid` / `nullCoalesce.offset` on `AiInteraction->context`: the column is cast to `array` in `casts()`; Larastan 3.10 does not apply it.
- `match.unhandled` in `SafeguardingController`, `MarketplacePageController` and `Marker`: guarded by `Rule::in`, `whereIn` on the route, and an exhaustive enum respectively.

The rest are model and relation type-inference gaps (`method.nonObject` 82, `nullsafe.neverNull` 61, `property.nonObject` 53). The baseline holds them, and it shrinks as EA-7 adds model property and relation types.

**C-05 is not a defect:** the `MessagingTest` failure happened while two test runs shared one checkout during the audit. `Storage::fake('safety')` wipes the shared fake-disk folder, so one run deleted the other's file. Five sequential full runs passed. | C-02, C-03, C-05. **C-01 needs the owner:** make "PHP suite (SQLite)", "PHP suite (PostgreSQL 16)", "Static analysis and dependency audit", "JS (tests, build, manifest)", "Signed-in smoke" and "Upgrade rehearsal" required checks on `main` (GitHub → Settings → Branches). C-04 (browser E2E in CI) stays open: the harness needs a seeded server and Chrome; recorded for EA-8 |
| EA-4 deploy | — | Deployed 2026-11-30 16:15 UTC (run 46459696389; backup and verify OK, 147 tables). Live: `/up` 200, `/login` → SSO, `security.txt` 200 | |
| EA-5 | this PR | Performance:
- **P-01:** profile text is checked by the cheap redactor first, so the safeguarding gate runs only when there are contact details to hide. Find-a-tutor went from 112 statements with 5 tutors and 290 with 20 to a flat count; `FindTutorQueryBudgetTest` fails on the old code.
- **P-04:** tutor discovery is ordered and paged in SQL with a daily rotation (`FairRotation`: a different multiplier modulo a prime each day, which spreads evenly; a daily offset only rotated one fixed order), instead of loading every tutor.
- **P-05:** matching's 300-candidate window rotates daily, so every tutor is considered on some day.
- **P-06:** indexes on all 122 foreign keys that had none, derived from the live schema. After it, 288 of 288 are covered; rollback removes exactly those indexes.
- **P-08:** `User::hasActiveGuardianLinks()` is memoised per request, replacing 4 identical queries.
- **P-02/P-03:** preflight now names the SQLite journal mode and transaction mode, and warns when sessions or cache sit on the SQLite file. Changing them is a host `.env` setting. | P-01, P-04, P-05, P-06, P-08; P-02/P-03 made visible. **Needs the owner:** on the host set `DB_JOURNAL_MODE=wal`, `DB_TRANSACTION_MODE=IMMEDIATE`, `SESSION_DRIVER=file`, `CACHE_STORE=file`. Open: P-07 (caching reference data, low), P-09 (ops counts, low) |
| EA-5 deploy | — | Deployed 2026-11-30 16:55 UTC (run 46465890289; backup 46465561797, verify 46465754740). Production preflight: 49 migrations applied, none pending, so the index migration ran. Live checks pass | |
| EA-6 | this PR | Accessibility, kept inside the Reading Room system (tokens only):
- **A-01:** shared `dot-ui` 0.6.2 (local package, commit 027d195). The account button's name is now hidden `.dh-sr` text inside it instead of an `aria-label`, in Blade, static and Vue, with parity tests green. Synced into Tutor. Other platforms get it on their next `dot-ui` sync.
- **A-02:** `role="img"` on the focusable `/ops` chart bars.
- **A-03:** the young step's "Ctrl K" hint takes the search pill's own ink (`--dsr-pill-ink`, about 15:1).
- **A-04:** search and filter forms named; duplicate region names on earnings, students and studio attempts renamed.
- **A-05:** 24 px breadcrumb targets, the past-papers "Filter papers" link, and young-step slot chips at the young control height.
- **A-06:** Jetstream section titles are `h2`.
- **F-01:** the tutor nav "Messages" item now falls back to `safety.conversations.index`.

**Re-sweep, 928 states:** 838 → 12 states with a serious violation. The last 12 (dark-theme young hint) were fixed and re-swept: 0. No horizontal scroll. Small targets: 72 → 18 states, which leaves only links inside sentences (the audit chain-check line and photo credits; WCAG 2.5.8 inline exception) plus the young slot chips, now fixed. Keyboard 184/184 (all six journeys), reduced motion 22/22. | A-01 to A-06, F-01. **F-02 is not a defect:** both Jetstream views are reachable only when the feature that registers their route is on (`hasApiFeatures()`, Fortify email verification). **F-05 is not a defect:** the "APP_URL is a local address" line came from the CI gate's localhost smoke job; the deploy job itself passes `APP_URL` |
| EA-7 | this PR | Code quality on the money path:
- **Q-02:** the operator screens (`Ops\MoneyController`) and the finance API (`FinanceOpsController`) perform the same five money actions: release, resolve issue, dispute outcome, payout failed, draft batch. They now share one FormRequest each (`app/Domain/Money/Http/Requests`). This fixed a real drift: the batch date allowed "today" on one and "now" on the other. `SharedOperatorRequestsTest` pins both controllers to the same classes.
- **Q-05:** `Curriculum::forPickers()` is the one curricula-with-active-levels query, replacing six copies.

**Q-04 (`BookingFlow`, 931 lines) is deliberately not split.** It is one transactional state machine (request, accept, decline, cancel, hold, approve, pay), covered by the marketplace, money and acceptance suites. A split without behaviour change carries more risk than it removes. The audit recommends extracting it only alongside a feature change that needs it. | Q-02 (the duplicated money actions), Q-05. Open: Q-02 for single-use validations elsewhere (low value), Q-03 (policies; `RouteAuthorizationMapTest` already guards the route map), Q-04 (by decision), Q-06 (Jetstream Teams is in use by the ecosystem team sync, so it stays) |
| EA-6 deploy | — | Deployed 2026-11-30 17:12 UTC (backup 46470031119, verify 46470166234). Live checks pass | |
| EA-7 deploy | — | Deployed 2026-11-30 17:35 UTC (run 46472563699; backup 46472262838, verify 46472418146). Live checks pass | |
| EA-8 | #67 | Operations:
- **O-02, readiness:** `GET /ready` returns 503 when the database, scheduler (5 min), queue (15 min) or notification deliveries (30 min overdue) stall. Session-less and throttled, for an outside uptime monitor.
- **O-02, alerts:** an `alert` log channel emails errors to `ALERT_EMAIL`, deduplicated per error per 15 min and capped at 10 an hour.
- **C-04:** an Accessibility workflow runs axe (`--ci`) and the keyboard journeys on pull requests that change views; it passed on its first CI run.
- **O-03, restore drill:** run 2026-11-30 with InfoDot `backups.yml` mode `restore-test`, key `tutor` (run 46473824195). Archive `tutor-20261130-172101` (3.1 MB) restored and integrity-checked in **1.87 s** (20.6 MB extracted). The application was never touched.

`R47_OPERATIONS.md` has rows for readiness and alerts. | O-02 (in code), O-03 (drill), C-04. **Needs the owner:** set `ALERT_EMAIL`; point an uptime monitor at `/ready`. O-04 (a failed deploy needs a person) is by design and documented in `R47_OPERATIONS.md` §5 |
| EA-9 | #68 | Independent re-audit (four fresh auditors, given the brief and the code, not the remediation scores) plus fixes for what they found:
- **N-1:** the team-invitation email escapes the team name, and known minors cannot invite outside addresses.
- **N-2:** a recent sign-in is required for trust-granting operator actions.
- **N-06:** `/ready` fails on deliveries that gave up.
- **N-04:** a foreign-key index guard test.
- **U-2:** a chosen grade with no papers is marked current.
- **U-6, U-8:** copy fixes. | see section 6 |
| EA-2/EA-3 deploy | — | Deployed together 2026-11-30 15:40 UTC (run 46452512774; backup 46452196058, verify 46452346366, 147 tables). The deploy workflow always deploys the tip of `main`, and both were already merged. Live: `/up` 200, `/login` → `/sso/login` → InfoDot `/oauth/authorize`, `security.txt` 200, a foreign Host header never reaches the app (the web server answers 301) | |

New finding while checking the deploy log: preflight passes `APP_URL https://tutor.infodot.co.za`, but the booking-readiness line in the same run says "APP_URL is a local address". **F-05 (Low):** a contradictory preflight message, to check in EA-7.

Deploy note for EA-3: turning on session encryption makes existing session rows unreadable, so everyone signed in is asked to sign in again once (through InfoDot, one click).

Note: `comms:prune` is not in the essential list, so under essential-only mode the retention runs only when the owner lifts the pause or runs it by hand.

## 6. Final scorecard (EA-9, 2026-11-30)

Scored by four independent auditors on `main` at `e80d5c7`, using the brief's weights and evidence only. Each auditor verified the claimed fixes itself. The scores are as they measured them, before the EA-9 fixes in #68. Those fixes close N-1 and N-2 (security), N-06 (operations) and U-2, U-6, U-8 (UX); they are not re-scored here.

| Area | Weight | Initial (EA-0) | Final (EA-9) | Basis |
| --- | ---: | ---: | ---: | --- |
| Security and data protection | 20% | 7.0 | **8.2** | No Critical or High. The stranger sweep over 409 parameterised routes found no leak: 2xx only on documented shared routes. All claimed fixes confirmed: composer audit clean, trusted hosts, operator step-up, reset enumeration, login cap, encrypted sessions, `security.txt`. Lost on the team-invitation Markdown injection (N-1, fixed in #68), no step-up on trust approvals (N-2, fixed in #68), HSTS 180 days without subdomains, and CSP `style-src 'unsafe-inline'`. |
| Functional correctness and regression stability | 15% | 6.5 | **7.5** | 1,358 tests, 0 failed. PHPStan gate green. The last 30 CI runs on main are green. Every route resolves. Lost on: no required checks or reviews on `main` (C-01, owner), and 7 skipped auth-feature tests. |
| UX/UI quality and usability | 15% | 7.0 | **7.8** | Verified on 12 screens at 390 and 1440 px: consistent Reading Room system, state-driven role homes, honest copy, written empty states, no overflow. Lost on 11 small defects (price shown two ways between find and storefront, young-home hero squeeze at 1440, empty-state hierarchy, a long booking page on phones). Dark theme and 768 px were not reviewed by eye. |
| Accessibility | 10% | 6.5 | **8.3** | axe in real Chrome: 466 states (light at 390 and 1440, dark at 390), 0 serious or critical, 0 violating nodes, AAA contrast on the young step. Keyboard: all journeys pass (two needed fresh fixtures). Reduced motion 22/22. Accessibility workflow in CI. Lost because no screen reader, real phone, Safari or Firefox was used. |
| Email and notification reliability | 10% | 6.0 | **3.5** | The code is strong: escaped templates, guardian and payout mail after commit, SMTP timeout, delivery ledger with retries, failures logged, retention. The score falls on production facts the code cannot change: **`MAIL_MAILER=log`, so no email reaches anyone**, and **no operator or safeguarding officer exists**, so incident alerts reach nobody (R-47 owner steps 7 and 9). `comms:prune` is paused under essential-only. |
| Performance and scalability | 10% | 6.5 | **7.0** | Statement counts stay flat as data grows (find-a-tutor 30 → 30 from 5 to 25 tutors; past papers, library). 288 of 288 foreign keys indexed. Discovery and matching are paged and rotated in SQL. Lost on production SQLite settings not verified (WAL, IMMEDIATE, sessions and cache on the database file; owner `.env`), `/ops` at about 70 statements, and some repeated lookups per page. |
| Code quality and architecture | 10% | 6.0 | **6.5** | Clear domain layout, shared money FormRequests, one curricula query, route-authorisation map test, PHPStan gate. Lost on the PHPStan baseline still at 469 (no new errors allowed, none removed yet), 194 inline validations, and 900+ line classes on the booking path (kept whole by decision). |
| Infrastructure and operational reliability | 10% | 5.5 | **5.5** | Strong deploy: restore points, preflight, crontab lock, smoke. Every phase backed up and verified before deploying. Restore drill passed in 1.87 s. `/ready` and the alert channel are in code. Lost because nothing yet alerts a person (no `ALERT_EMAIL`, no uptime monitor, mail is `log`), the production SQLite settings, nightly backups paused under essential-only, and a failed deploy needing a person (by design). |
| **Weighted total** | 100% | **6.5** | **7.0** | |

**The target of 9.5 is not reached, and the evidence says why.** The code-side findings are closed or decided. The gap is in items only the owner can do. Each would lift the scores directly:

1. **A real mail transport** (`MAIL_MAILER=smtp` with working credentials) and one live send verified to an inbox. Email moves from 3.5 to an estimated 8 or more.
2. **An administrator and two safeguarding officers** (`ops:grant`), so incident escalation reaches people.
3. **`ALERT_EMAIL`**, ideally an address not served by the app's own SMTP, and **an uptime monitor on `https://tutor.infodot.co.za/ready`**.
4. **Host `.env`:** `DB_JOURNAL_MODE=wal`, `DB_TRANSACTION_MODE=IMMEDIATE`, `SESSION_DRIVER=file`, `CACHE_STORE=file`; or the move to PostgreSQL (R-47 step 3).
5. **Required checks on `main`:** the six CI checks plus Accessibility.
6. **Essential-only cron:** decide whether nightly backups, `comms:prune`, `tutor:privacy-purge` and `safety:audit-verify` (POPIA retention and the audit-chain check) may run again.
7. **Paystack keys** (R-47 steps 10–11), so the paid journey can be exercised end to end.

### Remaining code-side items (low)

- ~~U-1, U-3, U-4, U-7, U-9, U-11~~ fixed after EA-9 (UX polish PR):
  - "from" on find-a-tutor prices that vary;
  - the head's action column wraps instead of squeezing the young headline;
  - the young step drops the shortcut hint and Dot Apps, and "Practise" no longer repeats;
  - quiet empty states inside panels;
  - the price in the booking page's opening line;
  - space after the guardian's urgent panel.

  Checked before and after with screenshots. A targeted axe re-sweep of the changed pages found 0 violations and 0 small targets.
- U-10 is not a defect: the head's book-spine band animates in. Captured after the animation, it is a complete shelf drawn on the rule; the auditor's screenshot caught it mid-animation.
- Grades 1–9 papers: added after EA-9 (#69). The DBE ANA tests and memos (2013–2015), ANA exemplars (2013) and diagnostic test items (2021–2024) are indexed and linked, about 764 files.
- N-02: shrink the PHPStan baseline by adding model property and relation types.
- ~~N-03~~ `User::hasTutorProfile()` is memoised per request: the shell header, role home and search ask once. (`learner_profiles` repeats remain on a learner's first visit only.)
- ~~N-05, N-06~~: the tutor's uploads are paginated (50); the course list stays whole by design (the bundle form needs every published course). `OrderLine::salesFor()` is the one sales query.
- ~~P-07, P-09~~: past-paper filter lists are cached per grade under a version the indexer bumps. The `/ops` overview figures are grouped: tutor statuses, resources, room posts and paid-line figures, one query each instead of one per figure.
- S-09 / HSTS: `includeSubDomains` and dropping `'unsafe-inline'` styles need fleet-wide agreement.
- Dependabot opened 16 update PRs (#48–#63), including Livewire 3 → 4. None is merged; each needs review, and the Livewire major needs its own migration.

