<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Domain\Safety\Models\GuardianLink;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Tutor's users table. Matching order and the claim flow live in
 * the package; this class only reads and writes users, and enforces Tutor's safeguarding rules at the two points that
 * matter:
 *
 *  - create(): only through NewAccountAdmission (an invited guardian). Never for an unknown person.
 *  - hasVerifiedEmail(): an account that carries authority or a child's protection (operator, tutor profile, any
 *    guardian link on either side) is never linked silently by email, even when both sides say verified. It goes
 *    through the emailed-code claim flow once.
 *
 * It never touches a password, 2FA settings, API tokens, sessions, age records or guardian links. With Dot Connect
 * switched on (R-81) the person joins the companies InfoDot lists for them after signing in, through the same sync the
 * older sign-in uses; with it off no team membership is touched.
 */
class TutorProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        if (! $user instanceof User || $user->email_verified_at === null) {
            return false;
        }

        return ! self::carriesAuthority($user);
    }

    /** Operators, tutors (payouts) and anyone on either side of a guardian link: proof of the mailbox first, every time. */
    public static function carriesAuthority(User $user): bool
    {
        return (bool) $user->is_platform_operator
            || $user->tutorProfile()->exists()
            || GuardianLink::query()->where(fn ($q) => $q->where('learner_id', $user->id)->orWhere('guardian_id', $user->id))->exists();
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        if (! NewAccountAdmission::allowed($claims['email'])) {
            Log::notice('Central sign-in refused: no account here and no usable guardian invitation for this address.');

            return null;
        }

        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // Company teams are not in the OIDC token, and the personal workspace is made at creation. With Dot Connect on
        // (R-81) the companies are read from InfoDot now; with it off this does nothing, as before.
        if ($user instanceof User) {
            $this->followBusinessContext($user);
        }
    }

    /**
     * R-81: with Connect on, the companies InfoDot lists are joined now and the person opens in the business they are
     * working in. This runs only once the sign-in has been admitted and completed exactly as before: who may have an
     * account (NewAccountAdmission), the claim flow and the mailbox proof are all decided earlier and none of them is
     * read or changed here. With Connect off this reads nothing. If InfoDot cannot be asked the sign-in completes as
     * it always did and the person lands where they were; InfoDot's next event or the next sign-in asks again. A
     * person InfoDot has suspended is not signed out here (InfoDot's own sign-in is what refuses them). Someone who
     * signs in again while present in a live classroom or sitting a timed assessment is not held up by any of this:
     * InfoDot is not asked and nothing is changed for them now. Team membership is all this touches: no learner
     * record, age record, consent, guardian link, lesson, attempt or payment is read or changed.
     */
    private function followBusinessContext(User $user): void
    {
        if (blank($user->infodot_user_uuid) || ! Connect::enabled()) {
            return;
        }

        try {
            app(FollowInfoDotContext::class)($user, atSignIn: true);
            $user->unsetRelation('currentTeam');
        } catch (ConnectUnavailable $e) {
            Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
    }
}
