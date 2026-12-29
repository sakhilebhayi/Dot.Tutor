<?php

/*
 * Six people act at the same moment. Everybody gets an answer in plain words, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Domain\Academic\Models\AcademicLevel;
use App\Domain\Academic\Models\Country;
use App\Domain\Academic\Services\LearnerProfiles;
use App\Domain\Ai\Models\AiQuestionDraft;
use App\Domain\Ai\Services\TutorAssistant;
use App\Domain\Classroom\Models\Classroom;
use App\Domain\Classroom\Services\ClassroomService;
use App\Domain\Classroom\Support\Admission;
use App\Domain\Community\Models\GroupMember;
use App\Domain\Community\Models\Room;
use App\Domain\Community\Models\RoomMember;
use App\Domain\Community\Models\StudyGroup;
use App\Domain\Community\Services\StudyGroups;
use App\Domain\Community\Services\TutorRooms;
use App\Domain\Learning\Enums\CourseStatus;
use App\Domain\Learning\Models\Assessment;
use App\Domain\Learning\Models\Course;
use App\Domain\Learning\Models\Enrolment;
use App\Domain\Learning\Models\LibraryResource;
use App\Domain\Learning\Models\QuestionBank;
use App\Domain\Learning\Services\AttemptService;
use App\Domain\Learning\Services\CoursePublisher;
use App\Domain\Learning\Services\LibraryService;
use App\Domain\Learning\Services\ProgressService;
use App\Domain\Marketplace\Services\ReviewService;
use App\Domain\Money\Exceptions\CheckoutRefused;
use App\Domain\Money\Models\Coupon;
use App\Domain\Money\Models\Order;
use App\Domain\Money\Models\PayoutAccount;
use App\Domain\Money\Models\Refund;
use App\Domain\Money\Services\Earnings;
use App\Domain\Money\Services\Orders;
use App\Domain\Money\Services\Payments;
use App\Domain\Money\Services\Payouts;
use App\Domain\Money\Services\Receipts;
use App\Domain\Money\Services\Refunds;
use App\Domain\Safety\Contracts\AuditLog;
use App\Domain\Safety\Models\GuardianApproval;
use App\Domain\Safety\Models\GuardianInvitation;
use App\Domain\Safety\Models\Incident;
use App\Domain\Safety\Services\AgeResolver;
use App\Domain\Safety\Services\DatabaseGuardianApprovals;
use App\Domain\Safety\Services\Guardians;
use App\Domain\Safety\Services\Incidents;
use App\Domain\Safety\Services\Messenger;
use App\Models\SessionRating;
use App\Models\TutorSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AcademicReferenceSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsMoney;
use Tests\Concerns\BuildsOfferings;
use Tests\Feature\Community\BuildsCommunity;
use Tests\Support\FakePaystack;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');

$paystack = new FakePaystack;
config(['money.paystack.secret_key' => 'sk_test_race', 'money.paystack.allow_live' => false, 'money.commission.default_percent' => 15, 'money.payouts.minimum_minor' => 10000,
    'mail.default' => 'array', 'security.payout_account_hold_hours' => 0]);
Http::preventStrayRequests();
Notification::fake(); // what the work tells people is not part of the moment

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    Http::fake(function (Request $request) use ($paystack, $id) {
        if ($request->method() === 'POST' && str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/refund')) {
            file_put_contents($id['sent'], "refund\n", FILE_APPEND | LOCK_EX);
            usleep(150_000); // Paystack takes its time, as it does
        }

        return $paystack->handle($request);
    });
    // Everything a page has read before the button is pressed is read before the moment, as it would be.
    $me = isset($id['people']) ? User::findOrFail($id['people'][$n]) : null;
    $me && Auth::setUser($me);
    $of = fn (string $model) => $model::query()->findOrFail($id['one']);
    $ready = match ($argv[1]) {
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create($id['email'], 'New Person', $id['uuid']),
        'company' => fn () => app(SyncTeamsFromInfoDot::class)($me, ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin']], 'current_team_uuid' => $id['uuid']]),
        'profile' => fn () => app(LearnerProfiles::class)->save($me, $id['answers']),
        'coupon' => fn () => app(Orders::class)->createOrder($me, [['type' => 'booking', 'id' => $id['lessons'][$n]]], "race-{$n}", $id['code']),
        'receipt' => (fn (Order $o) => fn () => app(Receipts::class)->issue($o, null))(Order::findOrFail($id['orders'][$n])),
        'refund' => (fn (Refund $r) => fn () => app(Refunds::class)->submit($r))($of(Refund::class)),
        'batch' => fn () => app(Payouts::class)->draftBatch(now()->addMinute(), $me),
        'review' => (fn (SessionRating $r) => fn () => app(ReviewService::class)->report($r, $me, 'Not true'))($of(SessionRating::class)),
        'library' => (fn (LibraryResource $r) => fn () => app(LibraryService::class)->review($me, $r, $n % 2 ? 'approved' : 'rejected', 'As seen'))($of(LibraryResource::class)),
        'room' => (fn (Room $r) => fn () => app(TutorRooms::class)->enrol($me, $r, null, null))($of(Room::class)),
        'group' => (fn (StudyGroup $g) => fn () => app(StudyGroups::class)->join($me, $g, null))($of(StudyGroup::class)->load('room')),
        'leave' => (fn (StudyGroup $g) => fn () => app(StudyGroups::class)->leave($me, $g))($of(StudyGroup::class)),
        'guardian' => (fn (GuardianInvitation $i) => fn () => app(Guardians::class)->accept($i, $id['token'], $me, CarbonImmutable::parse($id['born'])))($of(GuardianInvitation::class)),
        'ask' => (fn (TutorSession $s) => fn () => app(DatabaseGuardianApprovals::class)->request($me, 'booking', $s))($of(TutorSession::class)),
        'approval' => (fn (GuardianApproval $a) => fn () => app(DatabaseGuardianApprovals::class)->decide($a, $me, $n % 2 === 0))($of(GuardianApproval::class)),
        'certificate' => (fn (Enrolment $e) => fn () => app(ProgressService::class)->evaluateCompletion($e))($of(Enrolment::class)),
        'lesson' => (fn (Classroom $c) => fn () => app(ClassroomService::class)->join($c, $me, Admission::allow('student', now(), now()->addHour()), "window-{$n}"))($of(Classroom::class)),
        'end' => (fn (Classroom $c) => fn () => app(ClassroomService::class)->end($c, $me))($of(Classroom::class)),
        'message' => fn () => app(Messenger::class)->start($me, 'direct', null, [$id['people'][$n % 2 ? 0 : 1]], "Hello {$n}"),
        'attempt' => (fn (Assessment $a) => fn () => app(AttemptService::class)->start($me, $a))($of(Assessment::class)),
        'draft' => (fn (AiQuestionDraft $d) => fn () => app(TutorAssistant::class)->acceptDraft($me, $d))($of(AiQuestionDraft::class)),
        'incident' => (fn (Incident $i) => fn () => app(Incidents::class)->close($i, $me, "Closed by {$n}"))($of(Incident::class)),
        'late' => fn () => app(Incidents::class)->escalateOverdue(),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $ready();
        echo 'fine';
    } catch (ValidationException|CheckoutRefused|HttpException|ModelNotFoundException $e) {
        getenv('WHY') && fwrite(STDERR, $argv[1].': '.$e->getMessage()."\n");
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.3);
    // The cache is a real one, shared by all six: it is where two of them find out that the other is already sending the money.
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'file', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    getenv('WHY') && fwrite(STDERR, $all[1]->getErrorOutput());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() && in_array($p->getOutput(), ['fine', 'refused'], true) ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
    ksort($said);

    return $said;
}

$bad = 0;
/** @param int|null $fine how many should have been told yes; null when either answer is right */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?int $fine) use (&$bad): void {
    $ok = $ok && array_diff_key($said, ['fine' => 1, 'refused' => 1]) === [] && ($fine === null || ($said['fine'] ?? 0) === $fine);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$make = new class
{
    use BuildsCommunity, BuildsMoney, BuildsOfferings {
        BuildsCommunity::makeSubject insteadof BuildsMoney, BuildsOfferings;
    }

    /** Between grown-ups whose age is known: a lesson of a child asks a parent first, which has its own race. */
    protected function lesson(): array
    {
        $subject = $this->makeSubject('Race subject '.Str::random(6));
        $profile = $this->makeTutor(['hourly_rate' => 300], $subject);
        $learner = $this->adult('Lesson learner');

        return [$this->makeSession($profile, $learner, $subject, ['duration_minutes' => 60, 'currency' => 'ZAR']), $learner, $profile->user, $profile];
    }

    public function __call(string $method, array $with): mixed
    {
        return $this->{$method}(...$with);
    }
};
Http::fake(fn (Request $request) => $paystack->handle($request));
AcademicLevel::query()->exists() || app()->call([app(AcademicReferenceSeeder::class), 'run']);
$six = fn (string $name): array => array_map(fn (int $n) => $make->adult("{$name} {$n}"), range(0, 5));
$ids = fn (array $people): array => array_map(fn (User $u) => $u->id, $people);
$audits = fn (string $action, int $subject): int => DB::table('safety_audit_log')->where('action', $action)->where('subject_id', $subject)->count();
$paid = function (TutorSession $lesson, User $learner) use ($paystack): Order {
    $order = app(Orders::class)->createOrder($learner, [['type' => 'booking', 'id' => $lesson->id]], 'race-pay-'.$lesson->id);
    app(Orders::class)->startPayment($order, $learner);
    app(Payments::class)->verify($order->payments()->firstOrFail());
    $order->refresh();
    $order->isSettled() || throw new RuntimeException('the lesson was not paid: '.$order->status.' '.$paystack->lastReference());

    return $order;
};

for ($round = 1; $round <= (int) (getenv('ROUNDS') ?: 3); $round++) {
    $people = $six('Learner');
    $here = ['people' => $ids($people)];
    $one = fn (User $u): array => ['people' => array_fill(0, 6, $u->id)];
    $tutor = $make->approvedTutor('Race Tutor', true);
    $operator = $make->operator();

    $said = six('person', ['uuid' => (string) Str::uuid(), 'email' => $email = 'race-'.Str::uuid().'@example.test']);
    $found = DB::table('users')->where('email', $email)->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account", 6);

    $said = six('company', $here + ['uuid' => $new = (string) Str::uuid()]);
    $made = DB::table('teams')->where('infodot_team_uuid', $new)->get();
    $found = $made->count() === 1 ? 1 + DB::table('team_user')->where('team_id', $made[0]->id)->count() : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $made->count()." company, {$found} people", 6);

    $newcomer = $make->makeUser('Newcomer');
    $level = $make->grade();
    $said = six('profile', $one($newcomer) + ['answers' => ['country_id' => Country::query()->value('id'), 'academic_level_id' => $level->id, 'birth_year' => 1995, 'birth_month' => 5, 'subjects' => [$make->offering()->subject_id]]]);
    $found = DB::table('learner_profiles')->where('user_id', $newcomer->id)->count();
    $say('one first profile saved six times', $round, $found === 1, $said, "{$found} profile", 6);

    $lessons = array_map(fn () => $make->lesson(), range(0, 5));
    $coupon = Coupon::forceCreate(['code' => 'RACE'.$round.Str::upper(Str::random(6)), 'funded_by' => 'platform', 'kind' => 'percent', 'percent_bps' => 1000, 'currency' => 'ZAR', 'min_order_minor' => 0,
        'max_redemptions' => 1, 'per_user_limit' => 1, 'is_active' => true, 'created_by' => $operator->id]);
    $said = six('coupon', ['people' => $ids(array_column($lessons, 1)), 'lessons' => array_map(fn (array $l) => $l[0]->id, $lessons), 'code' => $coupon->code]);
    $found = DB::table('money_coupon_redemptions')->where('coupon_id', $coupon->id)->count();
    $say('a code with one use left, used by six', $round, $found === 1, $said, "{$found} use", 1);

    $orders = array_map(function () use ($make): Order {
        [$lesson, $learner] = $make->lesson();

        return app(Orders::class)->createOrder($learner, [['type' => 'booking', 'id' => $lesson->id]], 'race-receipt-'.$lesson->id);
    }, range(0, 5));
    $said = six('receipt', ['orders' => $all = array_map(fn (Order $o) => $o->id, $orders)]);
    $numbers = DB::table('money_receipts')->whereIn('order_id', $all)->pluck('number');
    $say('six receipts', $round, $numbers->unique()->count() === 6, $said, $numbers->unique()->count().' numbers', 6);

    [$lesson, $learner, $seller] = $make->lesson();
    $order = $paid($lesson, $learner);
    $refund = Refund::forceCreate(['order_id' => $order->id, 'order_line_id' => $order->lines()->value('id'), 'payment_id' => $order->payments()->value('id'), 'amount_minor' => 1000, 'currency' => 'ZAR', 'reason' => 'goodwill',
        'status' => Refund::REQUESTED, 'idempotency_key' => hash('sha256', Str::random()), 'requested_by' => $operator->id]);
    $sent = tempnam(sys_get_temp_dir(), 'race');
    $said = six('refund', ['one' => $refund->id, 'sent' => $sent]);
    $found = count(file($sent));
    unlink($sent);
    $say('one refund sent by six', $round, $found === 1 && $refund->refresh()->status === Refund::PROCESSED, $said, "sent {$found} times", 6);

    [$lesson, $learner, $seller] = $make->lesson();
    $paid($lesson, $learner);
    $lesson->forceFill(['status' => 'completed', 'starts_at' => now()->subDays(9)])->save();
    app(Earnings::class)->releaseDue(now()->addDays(20));
    DB::table('money_earnings')->where('seller_id', $seller->id)->update(['available_at' => now()->subHour()]);
    PayoutAccount::forceCreate(['user_id' => $seller->id, 'holder_name' => 'T Tutor', 'account_number' => '62001234567', 'bank_name' => 'A bank', 'bank_code' => '250655', 'account_last4' => '4567', 'blind_index' => hash('sha256', (string) $seller->id)]);
    $said = six('batch', $one($operator));
    $payouts = DB::table('money_payouts')->where('payee_id', $seller->id);
    $say('the payments of a week drawn up six times', $round, $payouts->count() === 1, $said, $payouts->count().' payout', 6);

    $review = SessionRating::forceCreate(['session_id' => $lesson->id, 'rated_by' => $learner->id, 'rating' => 5, 'review' => 'Clear lessons', 'status' => 'published']);
    $said = six('review', $here + ['one' => $review->id]);
    $found = DB::table('tutor_review_reports')->where('session_rating_id', $review->id)->count();
    $say('six people report one review', $round, $found === 6 && $review->refresh()->status === 'held', $said, "{$found} reports, {$review->status}", 6);

    $item = $make->libraryResource($tutor, 'pending_review');
    $said = six('library', $one($operator) + ['one' => $item->id]);
    $found = DB::table('learning_resource_reviews')->where('resource_id', $item->id)->count();
    $say('one library item approved and turned down', $round, $found === 6 && $item->refresh()->status->value === 'taken_down', $said, "{$found} answers kept, it is {$item->status->value}", 6);

    $room = app(TutorRooms::class)->create($tutor, ['curriculum_subject_level_id' => $make->offering()->id, 'audience' => Room::ADULT, 'title' => 'Race room', 'join_rule' => 'open', 'capacity' => 2]);
    $said = six('room', $here + ['one' => $room->id]);
    $in = RoomMember::where('room_id', $room->id)->where('role', 'learner')->where('status', 'active')->count();
    $say('two places in a room, asked for by six', $round, $in === 2 && $room->refresh()->seats_taken === 2, $said, "{$in} in, {$room->seats_taken} places taken", 2);

    $room = app(TutorRooms::class)->create($tutor, ['curriculum_subject_level_id' => $make->offering()->id, 'audience' => Room::ADULT, 'title' => 'Race room', 'join_rule' => 'open', 'capacity' => 5]);
    $said = six('room', $one($people[0]) + ['one' => $room->id]);
    $say('one person presses Join six times', $round, $room->refresh()->seats_taken === 1, $said, "{$room->seats_taken} places taken", 6);

    $group = StudyGroup::forceCreate(['room_id' => $room->id, 'owner_id' => $tutor->id, 'name' => 'Race group', 'size_cap' => 3, 'join_rule' => 'open', 'status' => 'active', 'members_count' => 1]);
    GroupMember::forceCreate(['group_id' => $group->id, 'user_id' => $tutor->id, 'role' => 'owner', 'status' => 'active', 'joined_at' => now()]);
    foreach ($people as $p) {
        RoomMember::updateOrCreate(['room_id' => $room->id, 'user_id' => $p->id], ['role' => 'learner', 'status' => 'active', 'joined_at' => now()]);
    }
    $said = six('group', $here + ['one' => $group->id]);
    $in = GroupMember::where('group_id', $group->id)->where('status', 'active')->count();
    $say('two places in a group, asked for by six', $round, $in === 3 && $group->refresh()->members_count === 3, $said, "{$in} in, counted {$group->members_count}", 2);

    $member = GroupMember::where('group_id', $group->id)->where('status', 'active')->where('role', 'member')->firstOrFail();
    $said = six('leave', ['people' => array_fill(0, 6, $member->user_id), 'one' => $group->id]);
    $in = GroupMember::where('group_id', $group->id)->where('status', 'active')->count();
    $say('one person presses Leave six times', $round, $in === 2 && $group->refresh()->members_count === 2, $said, "{$in} in, counted {$group->members_count}", null);

    $child = $make->child();
    $adult = $make->adult('Parent');
    $asked = app(Guardians::class)->invite($child, $adult->email, 'parent');
    parse_str((string) parse_url($asked['url'], PHP_URL_QUERY), $query);
    $born = app(AgeResolver::class)->birthDate($child)->toDateString();
    $said = six('guardian', $one($adult) + ['one' => $asked['invitation']->id, 'token' => $query['token'], 'born' => $born]);
    $found = DB::table('safety_guardian_links')->where('learner_id', $child->id)->count();
    $consents = DB::table('safety_consents')->whereIn('guardian_link_id', DB::table('safety_guardian_links')->where('learner_id', $child->id)->pluck('id'))->pluck('kind');
    $say('one invitation accepted six times', $round, $found === 1 && $consents->unique()->count() === $consents->count(), $said, "{$found} guardian, {$consents->count()} consents", 1);

    [$lesson] = $make->lesson();
    $said = six('ask', $one($child) + ['one' => $lesson->id]);
    $found = GuardianApproval::where('learner_id', $child->id)->count();
    $say('one question to a parent, six times', $round, $found === 1, $said, "{$found} question", 6);

    $question = GuardianApproval::where('learner_id', $child->id)->firstOrFail();
    $said = six('approval', $one($adult) + ['one' => $question->id]);
    $say('one question answered yes and no', $round, true, $said, 'it is '.$question->refresh()->status, 1);

    $subject = $make->offering()->subject_id;
    $course = Course::forceCreate(['owner_id' => $tutor->id, 'slug' => 'race-'.Str::lower(Str::random(8)), 'title' => 'Race course', 'description' => 'A short course about doing things at the same moment.', 'original_locale' => 'en', 'subject_id' => $subject,
        'objectives' => ['Learn'], 'prerequisites' => [], 'workload_minutes' => 30, 'pricing' => 'free', 'currency' => 'ZAR', 'completion_rule' => 'all_lessons', 'status' => CourseStatus::Draft]);
    $course->sections()->create(['title' => 'One', 'position' => 1])->lessons()->create(['course_id' => $course->id, 'title' => 'First', 'type' => 'text', 'body' => 'Text.', 'position' => 1]);
    app(CoursePublisher::class)->publish($course->fresh(), $tutor);
    $enrolment = app(ProgressService::class)->enrol($people[0], $course->fresh());
    $lessonId = $course->lessons()->value('id');
    DB::table('learning_lesson_progress')->insert(['enrolment_id' => $enrolment->id, 'lesson_id' => $lessonId, 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $said = six('certificate', $one($people[0]) + ['one' => $enrolment->id]);
    $found = DB::table('learning_certificates')->where('user_id', $people[0]->id)->pluck('id');
    $noted = $found->count() === 1 ? $audits('learning.certificate.issued', $found[0]) : 0;
    $say('one course finished six times', $round, $found->count() === 1 && $noted === 1, $said, "{$found->count()} certificate, written down {$noted} times", 6);

    [$lesson] = $make->lesson();
    $classroom = app(ClassroomService::class)->for($lesson);
    $said = six('lesson', $one($people[0]) + ['one' => $classroom->id]);
    $open = DB::table('classroom_attendance')->where('classroom_id', $classroom->id)->whereNull('left_at')->count();
    $say('one person walks into the lesson in six windows', $round, $open === 1, $said, "{$open} visit open", 6);

    $said = six('end', $one($tutor) + ['one' => $classroom->id]);
    $found = $audits('classroom.ended', $classroom->id);
    $say('one lesson ended six times', $round, $found === 1, $said, "written down {$found} times", 6);

    $pair = $six('Friend');
    $said = six('message', ['people' => [$pair[0]->id, $pair[1]->id, $pair[0]->id, $pair[1]->id, $pair[0]->id, $pair[1]->id]]);
    $found = DB::table('safety_conversation_participants')->where('user_id', $pair[0]->id)->pluck('conversation_id');
    $texts = DB::table('safety_messages')->whereIn('conversation_id', $found)->count();
    $say('two people write to each other for the first time', $round, $found->count() === 1 && $texts === 6, $said, "{$found->count()} conversation, {$texts} messages", 6);

    $bank = QuestionBank::create(['owner_id' => $tutor->id, 'title' => 'Race bank', 'topic' => 'Sums']);
    $sum = $bank->questions()->create(['type' => 'single_choice', 'prompt' => 'Q', 'options' => [['key' => 'a', 'text' => 'A'], ['key' => 'b', 'text' => 'B']], 'answer' => ['key' => 'a']]);
    $test = Assessment::create(['owner_id' => $tutor->id, 'title' => 'Race test', 'kind' => 'practice', 'max_attempts' => 1]);
    $test->questions()->attach($sum->id, ['position' => 1]);
    $said = six('attempt', $one($people[0]) + ['one' => $test->id]);
    $found = DB::table('learning_attempts')->where('assessment_id', $test->id)->count();
    $say('one test opened in six windows', $round, $found === 1, $said, "{$found} attempt", 6);

    $draft = AiQuestionDraft::forceCreate(['owner_id' => $tutor->id, 'bank_id' => $bank->id, 'type' => 'numeric', 'prompt' => 'What is 2 + 2?', 'answer' => ['value' => '4', 'tolerance' => '0'], 'marks' => 1, 'status' => 'draft']);
    $said = six('draft', $one($tutor) + ['one' => $draft->id]);
    $found = DB::table('learning_questions')->where('bank_id', $bank->id)->count() - 1;
    $say('one drafted question accepted six times', $round, $found === 1, $said, "{$found} question", 1);

    $incident = app(Incidents::class)->open('Race incident', 'high', $operator);
    DB::table('safety_incidents')->where('id', $incident->id)->update(['respond_by' => now()->subMinute()]);
    $said = six('late', []);
    $found = DB::table('safety_incident_events')->where('incident_id', $incident->id)->where('type', 'escalated')->count();
    $say('an unanswered report raised by six runs', $round, $found === 1, $said, "raised {$found} times", 6);

    $said = six('incident', $one($operator) + ['one' => $incident->id]);
    $found = DB::table('safety_incident_events')->where('incident_id', $incident->id)->where('type', 'closed')->count();
    $say('one report closed by six', $round, $found === 1, $said, "closed {$found} times", 1);
}

$broken = app(AuditLog::class)->verify();
$bad += $broken === null ? 0 : 1;
echo $broken === null ? 'ok   the audit trail of '.DB::table('safety_audit_log')->count()." lines is unbroken\n" : "FAIL the audit trail breaks at line {$broken}\n";
echo $bad === 0 ? "EVERY RACE CAME OUT RIGHT\n" : "{$bad} RACES WENT WRONG\n";
exit($bad === 0 ? 0 : 1);
