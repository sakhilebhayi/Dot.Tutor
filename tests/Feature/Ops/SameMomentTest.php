<?php

namespace Tests\Feature\Ops;

use App\Domain\Ai\Models\AiQuestionDraft;
use App\Domain\Ai\Services\TutorAssistant;
use App\Domain\Classroom\Models\Classroom;
use App\Domain\Classroom\Services\ClassroomService;
use App\Domain\Community\Models\Room;
use App\Domain\Community\Models\RoomMember;
use App\Domain\Community\Models\StudyGroup;
use App\Domain\Community\Services\StudyGroups;
use App\Domain\Community\Services\TutorRooms;
use App\Domain\Learning\Models\Assessment;
use App\Domain\Learning\Models\QuestionBank;
use App\Domain\Learning\Services\AttemptService;
use App\Domain\Money\Models\Refund;
use App\Domain\Money\Services\Refunds;
use App\Domain\Safety\Models\AuditEntry;
use App\Domain\Safety\Models\Consent;
use App\Domain\Safety\Models\GuardianApproval;
use App\Domain\Safety\Models\GuardianInvitation;
use App\Domain\Safety\Models\Incident;
use App\Domain\Safety\Services\AgeResolver;
use App\Domain\Safety\Services\DatabaseGuardianApprovals;
use App\Domain\Safety\Services\Guardians;
use App\Domain\Safety\Services\Incidents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsMoney;
use Tests\Feature\Community\BuildsCommunity;
use Tests\TestCase;

/** Two people have the same page open and both press a button: the second one's page shows what was true a moment ago. tests/Fixtures/tutor-race.php does the same with six real processes. */
class SameMomentTest extends TestCase
{
    use BuildsCommunity, BuildsMoney {
        BuildsCommunity::makeSubject insteadof BuildsMoney;
    }
    use RefreshDatabase;

    private function refused(callable $second): void
    {
        try {
            $second();
        } catch (ValidationException) {
            return;
        }
        $this->fail('The second one was not told that it had already been done.');
    }

    public function test_a_refund_that_was_sent_is_not_sent_again_from_a_page_opened_before(): void
    {
        $this->setUpPaystack();
        $order = $this->paidLessonOrder();
        $first = Refund::forceCreate(['order_id' => $order->id, 'order_line_id' => $order->lines()->value('id'), 'payment_id' => $order->payments()->value('id'), 'amount_minor' => 1000, 'currency' => 'ZAR', 'reason' => 'goodwill',
            'status' => Refund::REQUESTED, 'idempotency_key' => str_repeat('a', 64), 'requested_by' => $this->makeOperator()->id]);
        $second = Refund::query()->findOrFail($first->id);

        app(Refunds::class)->submit($first);
        $this->assertSame(Refund::PROCESSED, app(Refunds::class)->submit($second)->status);

        $this->assertSame(1, $this->paystack->calls('refund'));
    }

    public function test_an_invitation_makes_one_guardian_and_one_consent(): void
    {
        Notification::fake();
        $child = $this->child();
        $parent = $this->adult('Parent');
        $asked = app(Guardians::class)->invite($child, $parent->email, 'parent');
        parse_str((string) parse_url($asked['url'], PHP_URL_QUERY), $query);
        $second = GuardianInvitation::query()->findOrFail($asked['invitation']->id);
        $born = app(AgeResolver::class)->birthDate($child);

        app(Guardians::class)->accept($asked['invitation'], $query['token'], $parent, $born);
        $this->refused(fn () => app(Guardians::class)->accept($second, $query['token'], $parent, $born));

        $this->assertSame(1, Consent::query()->count());
    }

    public function test_a_parent_gives_one_answer(): void
    {
        Notification::fake();
        $child = $this->child();
        $parent = $this->linkGuardian($child)->guardian;
        [$lesson] = $this->lesson();
        $answers = app(DatabaseGuardianApprovals::class);
        $first = $answers->request($child, 'booking', $lesson);
        $second = GuardianApproval::query()->findOrFail($first->id);

        $answers->decide($first, $parent, false);
        $this->refused(fn () => $answers->decide($second, $parent, true));

        $this->assertSame(GuardianApproval::DECLINED, $first->refresh()->status);
    }

    public function test_a_place_is_given_back_once(): void
    {
        $this->seedAcademic();
        $tutor = $this->approvedTutor();
        $learner = $this->adult();
        $room = app(TutorRooms::class)->create($tutor, ['curriculum_subject_level_id' => $this->offering()->id, 'audience' => Room::ADULT, 'title' => 'Revision room', 'join_rule' => 'open', 'capacity' => 5]);
        app(TutorRooms::class)->enrol($this->adult(), $room, null, null);
        app(TutorRooms::class)->enrol($learner, $room, null, null);
        $first = RoomMember::query()->where('user_id', $learner->id)->firstOrFail();
        $second = RoomMember::query()->findOrFail($first->id);

        app(TutorRooms::class)->removeMember($tutor, $room, $first);
        app(TutorRooms::class)->removeMember($tutor, $room, $second);

        $this->assertSame(1, $room->refresh()->seats_taken);
    }

    public function test_somebody_who_was_turned_down_is_not_let_in_from_a_page_opened_before(): void
    {
        $this->seedAcademic();
        $owner = $this->adult();
        $learner = $this->adult();
        $room = $this->subjectRoom(Room::ADULT);
        $groups = app(StudyGroups::class);
        $group = $groups->create($owner, $room, ['name' => 'Crew', 'size_cap' => 3, 'join_rule' => Room::APPROVAL]);
        $first = $groups->join($learner, $group, null)['member'];
        $second = $first->newQuery()->findOrFail($first->id);

        $groups->decide($owner, $group, $first, false);
        $this->assertThrows(fn () => $groups->decide($owner, $group, $second, true));

        $this->assertSame(1, StudyGroup::query()->findOrFail($group->id)->members_count);
    }

    public function test_a_drafted_question_is_added_once(): void
    {
        $tutor = $this->makeTutor()->user;
        $bank = QuestionBank::create(['owner_id' => $tutor->id, 'title' => 'Bank', 'topic' => 'Sums']);
        $first = AiQuestionDraft::forceCreate(['owner_id' => $tutor->id, 'bank_id' => $bank->id, 'type' => 'numeric', 'prompt' => 'What is 2 + 2?', 'answer' => ['value' => '4', 'tolerance' => '0'], 'marks' => 1, 'status' => 'draft']);
        $second = AiQuestionDraft::query()->findOrFail($first->id);

        app(TutorAssistant::class)->acceptDraft($tutor, $first);
        $this->refused(fn () => app(TutorAssistant::class)->acceptDraft($tutor, $second));
        app(TutorAssistant::class)->discardDraft($tutor, AiQuestionDraft::query()->findOrFail($first->id));

        $this->assertSame(1, $bank->questions()->count());
        $this->assertSame('accepted', $first->refresh()->status);
    }

    public function test_a_lesson_ends_once_and_a_report_closes_once(): void
    {
        [$lesson, , $tutor] = $this->lesson();
        $first = app(ClassroomService::class)->for($lesson);
        $second = Classroom::query()->findOrFail($first->id);
        app(ClassroomService::class)->end($first, $tutor);
        app(ClassroomService::class)->end($second, $tutor);
        $this->assertSame(1, AuditEntry::query()->where('action', 'classroom.ended')->count());

        $operator = $this->operator();
        $report = app(Incidents::class)->open('Something happened', 'high', $operator);
        $again = Incident::query()->findOrFail($report->id);
        app(Incidents::class)->close($report, $operator, 'Spoken to everybody');
        $this->refused(fn () => app(Incidents::class)->close($again, $operator, 'Nothing found'));
        $this->refused(fn () => app(Incidents::class)->acknowledge($again, $operator));
        $this->assertSame('Spoken to everybody', $report->refresh()->outcome);
    }

    /** The second one waits for the first; what shows it is that the person's row is asked for before their attempts are counted. */
    public function test_the_learner_is_held_while_their_attempts_are_counted(): void
    {
        $learner = User::factory()->create();
        $test = Assessment::create(['owner_id' => null, 'title' => 'Test', 'kind' => 'practice', 'max_attempts' => 1]);
        DB::enableQueryLog();
        $this->refused(fn () => app(AttemptService::class)->start($learner, $test));

        $this->assertStringContainsString('users', DB::getQueryLog()[0]['query']);
    }
}
