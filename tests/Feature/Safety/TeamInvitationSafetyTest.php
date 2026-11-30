<?php

namespace Tests\Feature\Safety;

use App\Domain\Safety\Models\GuardianLink;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\InvitesTeamMembers;
use Laravel\Jetstream\Mail\TeamInvitation;
use Tests\TestCase;

/** EA-9 N-1: the team invitation email cannot carry a link someone typed, and a known minor cannot email outsiders. */
class TeamInvitationSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_team_name_is_never_a_link_in_the_invitation_email(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $owner->currentTeam->forceFill(['name' => 'Study [Verify your account](https://evil.example/login)'])->save();
        $invitation = $owner->currentTeam->teamInvitations()->create(['email' => 'friend@example.test', 'role' => 'editor']);

        $html = (new TeamInvitation($invitation))->render();

        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringContainsString('[Verify your account](https://evil.example/login)', html_entity_decode($html));
    }

    public function test_a_learner_with_a_guardian_cannot_invite_an_outside_address(): void
    {
        Mail::fake();
        $learner = User::factory()->withPersonalTeam()->create();
        $guardian = User::factory()->create();
        GuardianLink::query()->forceCreate(['guardian_id' => $guardian->id, 'learner_id' => $learner->id, 'relationship' => 'parent', 'status' => 'active']);

        try {
            app(InvitesTeamMembers::class)->invite($learner, $learner->currentTeam, 'stranger@example.test', 'editor');
            $this->fail('A known minor invited an outside address.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }
        Mail::assertNothingSent();
        $this->assertSame(0, Team::query()->find($learner->currentTeam->id)->teamInvitations()->count());
    }
}
