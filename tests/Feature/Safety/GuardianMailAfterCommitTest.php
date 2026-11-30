<?php

namespace Tests\Feature\Safety;

use App\Domain\Safety\Models\GuardianApproval;
use App\Domain\Safety\Notifications\GuardianAdded;
use App\Domain\Safety\Notifications\GuardianApprovalRequested;
use App\Domain\Safety\Notifications\GuardianInvited;
use App\Domain\Security\Notifications\PayoutAccountChanged;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

/** EA audit E-03/E-04: guardian and payout mail is queued after the surrounding transaction commits. */
class GuardianMailAfterCommitTest extends TestCase
{
    use RefreshDatabase;

    private function approval(): GuardianApproval
    {
        return (new GuardianApproval)->forceFill(['id' => 1, 'kind' => 'booking', 'summary' => 'Maths lesson', 'status' => GuardianApproval::PENDING]);
    }

    public function test_every_direct_mail_is_queued_after_commit(): void
    {
        foreach ([
            new GuardianApprovalRequested($this->approval(), 'Sipho Dlamini'),
            new GuardianInvited('Sipho Dlamini', 'parent', 'https://tutor.infodot.co.za/x', now()->addDay()),
            new GuardianAdded('Sipho', 'parent'),
            new PayoutAccountChanged('1234', 24),
        ] as $notification) {
            $this->assertInstanceOf(ShouldQueue::class, $notification, $notification::class);
            $this->assertTrue($notification->afterCommit, $notification::class.' must wait for the commit.');
        }
    }

    public function test_a_rolled_back_booking_sends_no_guardian_mail_and_a_committed_one_does(): void
    {
        // The real database queue: Queue::fake() records jobs at once and ignores after-commit.
        config(['queue.default' => 'database']);
        $guardian = User::factory()->create();

        try {
            DB::transaction(function () use ($guardian): void {
                Notification::send($guardian, new GuardianApprovalRequested($this->approval(), 'Sipho Dlamini'));
                throw new RuntimeException('booking failed after the request');
            });
        } catch (RuntimeException) {
            // the booking rolled back
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'A rolled-back booking must not queue guardian mail.');

        DB::transaction(fn () => Notification::send($guardian, new GuardianApprovalRequested($this->approval(), 'Sipho Dlamini')));
        $this->assertSame(2, DB::table('jobs')->count(), 'One queued job per channel: in-app and mail.');
        $this->assertStringContainsString(class_basename(SendQueuedNotifications::class), (string) DB::table('jobs')->value('payload'));
    }

    public function test_an_invitation_to_an_unverified_address_names_the_learner_by_first_name_only(): void
    {
        $mail = (new GuardianInvited('Sipho [Dlamini](https://evil.example)', 'parent', 'https://tutor.infodot.co.za/x', now()->addDay()))
            ->toMail(Notification::route('mail', 'someone@example.test'));

        $this->assertStringStartsWith('Sipho asked you', $mail->subject);
        $this->assertStringNotContainsString('Dlamini', implode(' ', $mail->introLines).$mail->subject);
    }
}
