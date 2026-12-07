<?php

namespace App\Listeners;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Events\ConnectEventReceived;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * A change InfoDot has just told Dot.Tutor about (R-81).
 *
 * Anything about a person known here (added, removed, another role): the package has already dropped what it held for
 * them, so InfoDot is asked now and the answer is applied as it is at sign-in (FollowInfoDotContext, and through it
 * the sign-in sync). The event is the prompt, never the authority: nobody gains or loses a company on an event alone.
 * If InfoDot cannot be asked this fails, and InfoDot sends the event again later. A person InfoDot has suspended is
 * not touched here and no session is ended by an event. A company's new name is taken as it is.
 *
 * A person who is present in a live classroom or sitting a timed assessment is not touched either
 * (FollowInfoDotContext::DEFERRED): the event is refused with 503, so nothing is recorded and InfoDot sends it again
 * later with growing delays, in order, until they have finished. Nothing is missed and nobody is interrupted.
 *
 * This runs on InfoDot's own server-to-server call, not on anyone's request, so it slows nobody. It changes company
 * memberships only: no lesson, booking, classroom, course, attempt, progress, payment, earning, payout, tutor profile,
 * learner record, age record, consent, guardian link or invitation is read or changed by any event. A closed company
 * changes nothing here by itself: each person leaves it as InfoDot stops listing them.
 *
 * Auto-discovered by Laravel from the handle() type-hint; do not also register it by hand or every event would be
 * applied twice.
 */
class ApplyConnectEvent
{
    /** What InfoDot is told to wait, at least, before sending a refused event again. */
    public const RETRY_AFTER_SECONDS = 300;

    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(ConnectEventReceived $event): void
    {
        if (str_starts_with($event->type, 'member.') && filled($event->personUuid)) {
            $user = User::where('infodot_user_uuid', $event->personUuid)->first();

            if ($user && ($this->follow)($user) === FollowInfoDotContext::DEFERRED) {
                throw new ServiceUnavailableHttpException(self::RETRY_AFTER_SECONDS, 'This person is in a lesson or an assessment. Send the event again later.');
            }

            return;
        }

        $name = $event->data['name'] ?? null;

        if ($event->type === ConnectEventReceived::COMPANY_UPDATED && filled($event->companyUuid) && is_string($name) && trim($name) !== '') {
            $team = Team::where('infodot_team_uuid', $event->companyUuid)->first();

            if ($team && $team->name !== $name) {
                $team->forceFill(['name' => mb_substr($name, 0, 255)])->save();
            }
        }
    }
}
