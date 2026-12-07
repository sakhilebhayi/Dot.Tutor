<?php

namespace App\Actions\Ecosystem;

use App\Domain\Classroom\Models\ClassroomAttendee;
use App\Domain\Learning\Models\Attempt;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot when they sign in and when InfoDot says something about them
 * changed (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and, when the answer differs from the one applied last, hands it to the same
 * sync the older sign-in uses (SyncTeamsFromInfoDot), in the shape that sync already reads. So there is one set of
 * rules and one way in and out:
 * - the person joins the companies InfoDot lists, with InfoDot's role and name (an owner or administrator creates the
 *   company's team here; a member joins one that exists); a company that may not use Dot.Tutor is left as it is;
 * - a company they hold here that InfoDot no longer lists is left by that sync's own revocation, exactly as at the
 *   older sign-in: the membership row goes, a current team that was it is cleared, and a company the person owns
 *   here is never detached (it is logged instead). It is the only removal in Dot.Tutor that needs no acting person
 *   (Jetstream's RemoveTeamMember is the team owner's or the member's own act, nothing listens to its event, and
 *   neither path keeps a record of its own).
 *
 * Where this runs. Dot.Tutor has no school or tutoring-company back office: a tutor is a person with their own
 * profile, a learner and a guardian are people, and the operators' console is the platform's, not a company's. So
 * there is no page where following the company during a session belongs, and NO request middleware calls this. It
 * runs in two places only: after a central sign-in has been admitted and completed (TutorProvisioner::afterSignIn),
 * and on InfoDot's own server-to-server event (ApplyConnectEvent). The library and past papers, lessons and the live
 * classroom (presence, polls, whiteboard, signalling), quizzes and assessments, guardian invitation links, payment
 * callbacks and webhooks never reach it.
 *
 * What a company membership is worth here, and so what joining or leaving one changes. A company is a Jetstream team
 * linked to InfoDot. It decides three things only: which company the person's signed-in area is checked against
 * (EnsureCompanyEntitled), which company their activity is counted under for Dot.Notify and Dot.Analytics, and what
 * the company switcher lists. Nothing else hangs on it. A lesson belongs to its tutor's profile and its learner; a
 * course, a paper, an attempt, a certificate, an order, an earning and a payout belong to a person. So when someone
 * leaves a company nothing about any of these is read or changed: lessons booked, confirmed, live or finished,
 * booking series and group seats, classrooms and their attendance, courses and enrolments, assessments and attempts,
 * progress, payments, refunds, earnings and payouts, tutor profiles, qualifications and screening, and every
 * learner's own record, age record, consent, guardian link and guardian invitation stay exactly as they are and with
 * whom they were. This class never reads, copies, logs or sends any of them: what goes to InfoDot is the person's
 * InfoDot id and nothing else.
 *
 * In the middle of something (DEFERRED). A person who is present in a live classroom right now (tutor, learner or
 * guardian), or who has a timed assessment running, is left completely alone: nothing is read from the cache,
 * InfoDot is not asked and nothing is changed, so losing a company can never put the company check between a learner
 * and their next answer, or between a tutor and the room. The check is two existence reads of this app's own
 * database (no row is loaded). At sign-in the change waits for InfoDot's next event or the next sign-in; an event is
 * refused so InfoDot sends it again later (see ApplyConnectEvent).
 *
 * The business InfoDot says is active becomes the current team at sign-in only. On an event the person stays where
 * they are unless they lose that company.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: nothing is changed here (InfoDot's own sign-in is what refuses them). */
    public const ENDED = 'ended';

    /** The person is in a live classroom or a timed assessment: nothing was read or changed, try again later. */
    public const DEFERRED = 'deferred';

    /** How long an applied answer is remembered. A different answer is applied whenever it arrives. */
    private const APPLIED_SECONDS = 86400;

    public function __construct(private PersonContext $context, private SyncTeamsFromInfoDot $sync) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no recent answer is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        if (self::inTheMiddleOfSomething($user)) {
            return self::DEFERRED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = self::appliedKey($user);

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, followActive: $atSignIn);

        Cache::put($key, $fingerprint, self::APPLIED_SECONDS);

        return self::APPLIED;
    }

    /** Where the fingerprint of the answer applied last for a person is kept. */
    public static function appliedKey(User $user): string
    {
        return 'dotconnect:applied:'.$user->getKey();
    }

    /**
     * Present in a live classroom (the classroom's own meaning of present: joined, and seen within its presence
     * window), or sitting a timed assessment whose time has not run out. An untimed attempt left open does not count:
     * it has no end, and would hold a change back for ever. Only whether such a row exists is asked.
     */
    public static function inTheMiddleOfSomething(User $user): bool
    {
        return ClassroomAttendee::query()->where('user_id', $user->getKey())->where('state', 'joined')
            ->where('last_seen_at', '>', now()->subSeconds((int) config('classroom.presence_seconds')))->exists()
            || Attempt::query()->where('user_id', $user->getKey())->whereNull('submitted_at')->where('status', 'in_progress')
                ->where('deadline_at', '>', now())->exists();
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.Tutor.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array{uuid: string, name: string, personal: bool, role: string, entitled: bool, access: ?string}>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
