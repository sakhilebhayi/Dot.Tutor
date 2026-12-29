<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Domain\Classroom\Models\Classroom;
use App\Domain\Classroom\Models\ClassroomAttendee;
use App\Domain\Learning\Models\Assessment;
use App\Domain\Learning\Models\Attempt;
use App\Domain\Safety\Models\AgeRecord;
use App\Domain\Safety\Models\GuardianInvitation;
use App\Domain\Safety\Models\GuardianLink;
use App\Domain\Safety\Services\Guardians;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Listeners\ApplyConnectEvent;
use App\Models\Team;
use App\Models\TutorProfile;
use App\Models\TutorSession;
use App\Models\User;
use App\Sso\TutorProvisioner;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Http\Middleware\ReportBusinessChoice;
use Dot\Connect\Tests\Support\FakeHub;
use Dot\SsoClient\Tests\Support\FakeIdp;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Tests\Feature\Classroom\BuildsClassroom;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Tutor follow InfoDot when they sign in centrally,
 * and InfoDot's changes arrive as events that make this app ask InfoDot again. Joining and leaving both go through
 * the sync the older sign-in uses (SyncTeamsFromInfoDot), so a company is left exactly one way and its owner never is.
 *
 * Children first. Dot.Tutor has no company back office, so no page or request follows during a session: the library,
 * lessons, the live classroom, assessments, guardian links and payments never do any Connect work, whoever is signed
 * in. Who may have an account is decided exactly as before, ahead of any of this. A person present in a live
 * classroom or sitting a timed assessment is left alone until they have finished. Nothing about a lesson, a learner,
 * an age record, a consent, a guardian link, an attempt or a payment changes when someone leaves a company. With
 * Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use BuildsClassroom;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const COLLEAGUE = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    private const NEWCOMER = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    /** The only tables a change of company may touch. Every other table is compared before and after. */
    private const COMPANY_TABLES = ['teams', 'team_user', 'users', 'dotconnect_events', 'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    private FakeHub $hub;

    private FakeIdp $idp;

    /** An adult whose account is linked to InfoDot. */
    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();

        $this->hub = (new FakeHub)->install();
        $this->idp = (new FakeIdp)->install();
        // Anything else this app asks another host gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        config([
            // The older company check is not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'tutor',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotsso.provisioner' => TutorProvisioner::class,
            'dotsso.enabled' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'tutor',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = str_replace('`', '"', $query->sql);
            }
        });

        $this->user = $this->adult('Ada Tutor');
        $this->user->forceFill(['infodot_user_uuid' => self::PERSON])->save();
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about a person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active', string $person = self::PERSON): void
    {
        $this->hub->people[$person] = [
            'contract' => 1,
            'platform' => 'tutor',
            'person' => ['uuid' => $person, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    /** A company that exists here and is owned by someone else. */
    private function existing(string $uuid, string $name): Team
    {
        return Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor', ?User $member = null): Team
    {
        $team = $this->existing($uuid, $name);
        $team->users()->attach(($member ?? $this->user)->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team, ?User $user = null): ?string
    {
        return DB::table('team_user')->where('team_id', $team->id)->where('user_id', ($user ?? $this->user)->id)->value('role');
    }

    /** The hook the central sign-in runs once a person has been admitted and signed in. */
    private function afterSignIn(?User $user = null): void
    {
        $user ??= $this->user->fresh();

        app(TutorProvisioner::class)->afterSignIn($user, ['sub' => (string) $user->infodot_user_uuid]);
    }

    /** A whole central sign-in, from this app to InfoDot and back, as a browser makes it. */
    private function signInVia(array $claims): TestResponse
    {
        config(['dotsso.enabled' => true]);

        $response = $this->get('/sso/login')->assertRedirect();
        $authorize = FakeIdp::authorizeParams($response->headers->get('Location'));
        $code = $this->idp->approve($authorize, $claims);

        return $this->get('/sso/callback?'.http_build_query(['code' => $code, 'state' => $authorize['state']]));
    }

    /**
     * Everything this app holds apart from companies and their memberships, one hash per table: lessons, classrooms,
     * courses, attempts, payments, tutor profiles, age records, consents, guardian links and the rest. Rows are put in
     * order here, by their own content: not every table has an id column, and nothing here depends on the database's
     * own order.
     *
     * @return array<string, string>
     */
    private function books(): array
    {
        $state = [];

        foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
            $name = (string) $table['name'];

            if (in_array($name, self::COMPANY_TABLES, true)) {
                continue;
            }

            $rows = DB::table($name)->get()->map(fn (object $row): string => (string) json_encode($row))->sort()->values()->all();
            $state[$name] = count($rows).':'.hash('sha256', (string) json_encode($rows));
        }

        return $state;
    }

    /**
     * Every account as it stands, less the two things a change of company may touch on the person it is about (their
     * current team and when the row was last saved). Everyone else's row is whole.
     *
     * @return list<string>
     */
    private function accounts(User $about): array
    {
        return DB::table('users')->get()->map(function (object $row) use ($about): string {
            $row = (array) $row;

            if ((int) $row['id'] === (int) $about->id) {
                unset($row['current_team_id'], $row['updated_at']);
            }

            return (string) json_encode($row);
        })->sort()->values()->all();
    }

    /**
     * Every Dot Connect cache key read or written while $work ran.
     *
     * @return list<string>
     */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliverEvent(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'tutor']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> every statement that changed the database while $work ran */
    private function writesDuring(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return $this->writes;
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        return array_values(array_filter($this->writesDuring($work), fn (string $sql) => preg_match('/^\s*delete from "team_user"/i', $sql) === 1));
    }

    /** The sync, counted: how many times anything asked it to change a membership. */
    private function countSyncCalls(int &$calls): void
    {
        $sync = app(SyncTeamsFromInfoDot::class);
        $this->app->bind(SyncTeamsFromInfoDot::class, function () use (&$calls, $sync) {
            return new class($calls, $sync) extends SyncTeamsFromInfoDot
            {
                public function __construct(private int &$calls, private SyncTeamsFromInfoDot $real) {}

                public function __invoke(User $user, array $identity, bool $followActive = true): void
                {
                    $this->calls++;
                    ($this->real)($user, $identity, $followActive);
                }
            };
        });
    }

    /** The person is in a live classroom right now, as the classroom itself counts presence. */
    private function presentInALiveClassroom(User $user, ?int $secondsAgo = 0): ClassroomAttendee
    {
        [, $profile] = $this->tutor('Room Tutor');
        $session = $this->lesson($profile, $this->adult('Room Learner'), -5);
        $classroom = Classroom::create(['tutor_session_id' => $session->id, 'room_key' => Str::random(24), 'status' => 'live', 'started_at' => now()]);

        return ClassroomAttendee::create([
            'classroom_id' => $classroom->id, 'user_id' => $user->id, 'role' => 'learner', 'state' => 'joined',
            'client_id' => 'tab-a', 'last_seen_at' => now()->subSeconds((int) $secondsAgo),
        ]);
    }

    /** An attempt the person has open: timed (minutes left, negative when the time has run out) or untimed (null). */
    private function openAttempt(User $user, ?int $minutesLeft): Attempt
    {
        $assessment = Assessment::create(['owner_id' => null, 'title' => 'Term test', 'kind' => 'practice', 'time_limit_minutes' => $minutesLeft === null ? null : 30]);

        return Attempt::create([
            'assessment_id' => $assessment->id, 'user_id' => $user->id, 'question_order' => [], 'status' => 'in_progress',
            'started_at' => now()->subMinutes(5), 'deadline_at' => $minutesLeft === null ? null : now()->addMinutes($minutesLeft),
        ]);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_tutor_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('tutor', $own['platform']);
        $this->assertSame('tutor', (require config_path('ecosystem.php'))['infodot']['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
        // The package's own default stands: the one route that reports the business chosen here is Jetstream's company switch.
        $this->assertSame(['current-team.update'], (array) config('dotconnect.business_choice.routes', []));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $keys = $this->connectCacheKeys(function () use ($team): void {
            $this->actingAs($this->user->fresh())->get(route('dashboard'));
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertNotFound();
            $this->deliverEvent('company.updated', self::ACME, null, ['name' => 'Renamed'])->assertNotFound();
            $this->assertSame('Acme', $team->fresh()->name);
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has(FollowInfoDotContext::appliedKey($this->user)));
        $this->assertSame(0, DB::table('dotconnect_events')->count());
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);
        $before = $this->user->fresh()->getAttributes();

        $keys = $this->connectCacheKeys(function (): void {
            $this->writesDuring(fn () => $this->afterSignIn());
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
        // As before this change: the sign-in hook writes nothing at all.
        $this->assertSame([], $this->writes);
        $this->assertSame($before, $this->user->fresh()->getAttributes());
    }

    public function test_with_connect_off_a_whole_central_sign_in_is_as_it_was(): void
    {
        config(['dotconnect.enabled' => false]);
        $acme = $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);

        $this->signInVia(['sub' => self::PERSON, 'email' => $this->user->email])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame([], $this->hub->requests);
        $this->assertNull($this->role($acme));
    }

    // ---- where it runs, and where it never does ---------------------------------------------------

    public function test_no_request_middleware_follows_and_no_route_or_group_carries_one(): void
    {
        $this->assertFalse(class_exists('App\\Http\\Middleware\\FollowBusinessContext'), 'Dot.Tutor has no company back office: there is no in-session follow.');

        // The package adds one thing to the web group, its own report of the company chosen in the switcher. This app adds nothing.
        $web = Route::getMiddlewareGroups()['web'];
        $this->assertSame([ReportBusinessChoice::class], array_values(array_filter($web, fn ($m) => is_string($m) && str_contains($m, 'Connect'))));

        $app = collect(Route::getRoutes()->getRoutes())
            ->flatMap(fn (RoutingRoute $route) => Route::gatherRouteMiddleware($route))
            ->filter(fn ($m) => is_string($m) && (str_contains($m, 'FollowBusinessContext') || str_contains($m, 'FollowInfoDot')))
            ->unique()->values()->all();
        $this->assertSame([], $app);

        // Livewire carries the company check with it, as before, and nothing of Connect's.
        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains(EnsureCompanyEntitled::class, $persistent);
        $this->assertSame([], array_values(array_filter($persistent, fn ($m) => str_contains((string) $m, 'Connect') || str_contains((string) $m, 'Follow'))));

        // The only routes that speak Connect are the package's own, server to server.
        $connect = collect(Route::getRoutes()->getRoutes())->filter(fn (RoutingRoute $r) => str_starts_with((string) $r->getName(), 'dotconnect.'))
            ->map(fn (RoutingRoute $r) => $r->uri())->sort()->values()->all();
        $this->assertSame(['api/connect/v1/events', 'api/connect/v1/health', 'api/connect/v1/open', 'api/connect/v1/records', 'api/connect/v1/summary'], $connect);
    }

    public function test_no_page_does_any_connect_work_even_for_someone_infodot_has_suspended(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->makeTutor([], null, $this->user);
        $this->infodotSays([], null, 'suspended');

        $pages = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $r) => in_array('GET', $r->methods(), true) && ! str_contains($r->uri(), '{'))
            ->reject(fn (RoutingRoute $r) => str_starts_with($r->uri(), 'api/connect/') || str_starts_with($r->uri(), '_boost') || str_starts_with($r->uri(), 'sso/'))
            ->map(fn (RoutingRoute $r) => $r->uri())->unique()->values();
        $this->assertGreaterThan(100, $pages->count());
        foreach (['dashboard', 'learning/library', 'learning/past-papers', 'learning/assessments', 'classroom', 'learn', 'teach', 'guardian', 'find-a-tutor', '/'] as $expected) {
            $this->assertContains($expected, $pages->all(), "the sweep must cover /{$expected}");
        }

        $keys = $this->connectCacheKeys(function () use ($pages): void {
            foreach ($pages as $uri) {
                $status = $this->actingAs($this->user->fresh())->get('/'.ltrim($uri, '/'))->getStatusCode();
                $this->assertLessThan(500, $status, "GET /{$uri} failed");
                $this->assertTrue(Auth::guard('web')->check(), "signed out by GET /{$uri}");
            }
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_lesson_in_the_live_classroom_does_no_connect_work(): void
    {
        [$tutorUser, $profile] = $this->tutor();
        $tutorUser->forceFill(['infodot_user_uuid' => self::NEWCOMER])->save();
        $learner = $this->adult('Learner');
        $learner->forceFill(['infodot_user_uuid' => self::COLLEAGUE])->save();
        $session = $this->lesson($profile, $learner, -1);
        $this->infodotSays([], null, 'suspended', self::NEWCOMER);
        $this->infodotSays([], null, 'suspended', self::COLLEAGUE);

        $keys = $this->connectCacheKeys(function () use ($tutorUser, $learner, $session): void {
            $this->joinAs($tutorUser, $session)->assertSuccessful();
            $this->joinAs($learner, $session, 'tab-b')->assertSuccessful();
            $this->pollAs($learner, $session, 'tab-b')->assertSuccessful();
            $this->pollAs($tutorUser, $session)->assertSuccessful();
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertAuthenticated('web');
    }

    // ---- at sign-in ------------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = $this->existing(self::ACME, 'Acme');
        $globex = $this->existing(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        $this->afterSignIn();

        $this->assertSame('editor', $this->role($acme));
        $this->assertSame('admin', $this->role($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_whole_central_sign_in_joins_the_companies_once_the_person_is_signed_in(): void
    {
        $acme = $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);

        $this->signInVia(['sub' => self::PERSON, 'email' => $this->user->email])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame('editor', $this->role($acme));
        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_a_company_the_person_owns_in_infodot_is_created_here_and_an_ordinary_member_never_creates_one(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner'), $this->company(self::GLOBEX, 'Globex', 'editor')], self::ACME);

        $this->afterSignIn();

        $acme = Team::where('infodot_team_uuid', self::ACME)->firstOrFail();
        $this->assertSame($this->user->id, $acme->user_id);
        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
    }

    public function test_a_company_that_may_not_use_tutor_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'editor', allowed: false)], self::ACME);

        $this->afterSignIn();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('admin', $this->role($globex));
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->deliverEvent('member.added', self::ACME, self::PERSON)->assertOk();
        $this->assertNotSame($acme->id, $this->user->fresh()->current_team_id);

        $this->afterSignIn();

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && $logged->message === 'Dot Connect: the business context could not be read at sign-in.' ? 1 : 0;
        });

        $this->signInVia(['sub' => self::PERSON, 'email' => $this->user->email])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame(1, $warnings);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_someone_infodot_has_suspended_or_does_not_know_is_left_exactly_as_they_are_at_sign_in(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);

        $this->infodotSays([], null, 'suspended');
        $suspended = $this->writesDuring(fn () => $this->afterSignIn());

        unset($this->hub->people[self::PERSON]);
        Cache::flush();
        $unknown = $this->writesDuring(fn () => $this->afterSignIn());

        $this->assertSame([[], []], [$suspended, $unknown]);
        $this->assertSame('editor', $this->role($team));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = $this->adult('Local Only');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $keys = $this->connectCacheKeys(fn () => app(TutorProvisioner::class)->afterSignIn($local, ['sub' => self::PERSON]));

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    // ---- who may have an account is decided first, exactly as before -------------------------------

    public function test_an_unknown_person_still_gets_no_account_and_infodot_is_not_asked_about_their_companies(): void
    {
        $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME, person: self::NEWCOMER);

        $keys = $this->connectCacheKeys(function (): void {
            $this->signInVia(['sub' => self::NEWCOMER, 'email' => 'child@example.test', 'name' => 'Maybe A Child'])
                ->assertStatus(403)->assertSee('no Dot.Tutor account', false);
        });

        $this->assertGuest();
        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertSame(0, User::where('email', 'child@example.test')->count());
        $this->assertSame(0, User::where('infodot_user_uuid', self::NEWCOMER)->count());
        $this->assertSame(0, DB::table('team_user')->count());
    }

    public function test_an_invited_guardian_is_admitted_as_before_and_only_then_joins_their_company(): void
    {
        $learner = $this->child('Learner');
        Notification::fake();
        $invitation = app(Guardians::class)->invite($learner, 'parent@example.test', 'parent')['invitation'];
        $acme = $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME, person: self::NEWCOMER);
        $learnerBefore = (array) DB::table('users')->where('id', $learner->id)->first();
        $ages = AgeRecord::count();

        $this->signInVia(['sub' => self::NEWCOMER, 'email' => 'parent@example.test', 'name' => 'Pat Parent'])->assertRedirect('/dashboard');

        $guardian = User::where('email', 'parent@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($guardian);
        $this->assertSame('editor', $this->role($acme, $guardian));
        // Still a bare account: the company is all that was added. The guardian link still needs the signed link, the
        // token, a birth date and consent, and the invitation is still waiting for them.
        $this->assertFalse((bool) $guardian->is_platform_operator);
        $this->assertSame(0, TutorProfile::where('user_id', $guardian->id)->count());
        $this->assertSame(0, AgeRecord::where('user_id', $guardian->id)->count());
        $this->assertSame($ages, AgeRecord::count());
        $this->assertSame(0, GuardianLink::count());
        $this->assertNull(GuardianInvitation::findOrFail($invitation->id)->accepted_at);
        $this->assertSame($learnerBefore, (array) DB::table('users')->where('id', $learner->id)->first());
    }

    public function test_an_invitation_that_is_no_longer_usable_still_opens_nothing_with_connect_on(): void
    {
        Notification::fake();
        $invitation = app(Guardians::class)->invite($this->child('Learner'), 'parent@example.test', 'parent')['invitation'];
        $invitation->forceFill(['revoked_at' => now()])->save();
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME, person: self::NEWCOMER);

        $this->signInVia(['sub' => self::NEWCOMER, 'email' => 'parent@example.test'])->assertStatus(403);

        $this->assertGuest();
        $this->assertSame([], $this->hub->requests);
        $this->assertSame(0, User::where('email', 'parent@example.test')->count());
        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    // ---- in the middle of something --------------------------------------------------------------

    public function test_someone_who_signs_in_again_during_a_timed_assessment_is_not_held_up_and_nothing_is_changed(): void
    {
        $acme = $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $attempt = $this->openAttempt($this->user, 20);
        $before = $this->user->fresh()->getAttributes();

        $keys = $this->connectCacheKeys(function (): void {
            $this->assertSame([], $this->writesDuring(fn () => $this->afterSignIn()));
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertNull($this->role($acme));
        $this->assertSame($before, $this->user->fresh()->getAttributes());

        // The next sign-in after they have handed in does it.
        $attempt->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
        $this->afterSignIn();
        $this->assertSame('editor', $this->role($acme));
        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_present_in_a_live_classroom_is_left_alone_at_sign_in(): void
    {
        $acme = $this->existing(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->presentInALiveClassroom($this->user);

        $keys = $this->connectCacheKeys(fn () => $this->afterSignIn());

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertNull($this->role($acme));
    }

    public function test_in_the_middle_of_something_means_present_in_a_classroom_or_a_timed_attempt_still_running(): void
    {
        $this->assertFalse(FollowInfoDotContext::inTheMiddleOfSomething($this->user));

        // An untimed attempt left open, a timed one whose time has run out, and one handed in: none holds anything back.
        $this->openAttempt($this->user, null);
        $this->openAttempt($this->user, -1);
        $this->openAttempt($this->user, 20)->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
        $this->assertFalse(FollowInfoDotContext::inTheMiddleOfSomething($this->user));

        // Someone else's assessment and someone else's classroom are not this person's.
        $other = $this->adult('Other');
        $this->openAttempt($other, 20);
        $this->presentInALiveClassroom($other);
        $this->assertFalse(FollowInfoDotContext::inTheMiddleOfSomething($this->user));
        $this->assertTrue(FollowInfoDotContext::inTheMiddleOfSomething($other));

        // A classroom the person has dropped out of (not seen within the presence window), or has left.
        $seat = $this->presentInALiveClassroom($this->user, (int) config('classroom.presence_seconds') + 5);
        $this->assertFalse(FollowInfoDotContext::inTheMiddleOfSomething($this->user));
        $seat->forceFill(['last_seen_at' => now()])->save();
        $this->assertTrue(FollowInfoDotContext::inTheMiddleOfSomething($this->user));
        $seat->forceFill(['state' => 'left'])->save();
        $this->assertFalse(FollowInfoDotContext::inTheMiddleOfSomething($this->user));

        $this->openAttempt($this->user, 20);
        $this->assertTrue(FollowInfoDotContext::inTheMiddleOfSomething($this->user));
    }

    public function test_an_event_about_someone_sitting_an_assessment_is_sent_back_and_applied_when_they_have_finished(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        $attempt = $this->openAttempt($this->user, 20);
        $id = (string) Str::uuid();
        $before = $this->user->fresh()->getAttributes();

        $keys = $this->connectCacheKeys(function () use ($id): void {
            $writes = $this->writesDuring(function () use ($id): void {
                $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)
                    ->assertStatus(503)->assertHeader('Retry-After', (string) ApplyConnectEvent::RETRY_AFTER_SECONDS);
            });
            // The event's own record was rolled back with it; nothing else was written.
            $this->assertSame([], array_values(array_filter($writes, fn (string $sql) => ! str_contains($sql, 'dotconnect_events'))));
        });

        // The package checks the pass and drops what it held for the person (its own keys); the follow read and wrote nothing.
        $this->assertSame([], array_values(array_filter($keys, fn (string $key) => preg_match('/^dotconnect:(context|jwks|pass-epoch):/', $key) !== 1)));
        $this->assertFalse(Cache::has(FollowInfoDotContext::appliedKey($this->user)));
        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
        $this->assertSame('editor', $this->role($team));
        $this->assertSame($before, $this->user->fresh()->getAttributes());
        $this->assertSame('in_progress', $attempt->fresh()->status);

        // InfoDot sends the same event again once they have handed in.
        $attempt->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();
        $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertNull($this->role($team));
        $this->assertNull($this->user->fresh()->current_team_id);
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_an_event_about_a_tutor_in_a_live_classroom_waits_until_they_have_left_the_room(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $seat = $this->presentInALiveClassroom($this->user);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertStatus(503);
        $this->assertSame('editor', $this->role($team));
        $this->assertSame(0, DB::table('dotconnect_events')->count());

        $seat->forceFill(['state' => 'left'])->save();
        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
        $this->assertNull($this->role($team));
    }

    public function test_a_company_renamed_in_infodot_is_renamed_whoever_is_in_a_lesson(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->presentInALiveClassroom($this->user);

        $this->deliverEvent('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once_without_being_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertNull($person->current_team_id);
        $this->assertTrue($person->currentTeam->personal_team);
        // Their own session goes on in their own workspace.
        $this->flushHeaders()->actingAs($person)->get(route('profile.show'))->assertOk();
        $this->assertAuthenticatedAs($person);
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $colleague = $this->adult('Colleague');
        $acme->users()->attach($colleague->id, ['role' => 'editor']);
        $this->infodotSays([$this->company(self::GLOBEX, 'Globex', 'editor')]);
        $calls = 0;
        $this->countSyncCalls($calls);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliverEvent('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertSame(1, $calls);
        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the one membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
        $this->assertSame('editor', $this->role($acme, $colleague));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_an_unchanged_answer_writes_nothing_but_the_events_own_record(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON)->assertOk();
        $before = $this->user->fresh()->getAttributes();

        $writes = $this->writesDuring(fn () => $this->deliverEvent('member.role_changed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']));

        $this->assertCount(1, $writes);
        $this->assertStringContainsString('dotconnect_events', $writes[0]);
        $this->assertSame($before, $this->user->fresh()->getAttributes());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        $refusals = [];
        Log::listen(function ($logged) use (&$refusals): void {
            if ($logged->message === 'InfoDot no longer lists a company this person owns locally.') {
                $refusals[] = $logged->context;
            }
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();
            $this->afterSignIn();
        });

        $this->assertSame([], $removals);
        $this->assertSame(['team_id' => $team->id, 'user_id' => $this->user->id], $refusals[0]);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_an_event_about_a_suspended_person_changes_nothing_and_ends_no_session(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->flushHeaders()->actingAs($this->user->fresh())->get(route('profile.show'))->assertOk();
    }

    public function test_an_added_or_role_change_event_is_followed_at_once_and_the_person_stays_where_they_are_working(): void
    {
        $team = $this->existing(self::ACME, 'Acme');
        $this->user->switchTeam($this->user->personalTeam());
        $workspace = $this->user->fresh()->current_team_id;

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->deliverEvent('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));

        // A role this app does not have becomes the least it has.
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'auditor')], self::ACME);
        $this->deliverEvent('member.role_changed', self::ACME, self::PERSON, ['role' => 'auditor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->assertSame($workspace, $this->user->fresh()->current_team_id);
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'tutor']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliverEvent('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_or_a_closed_company_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $books = $this->books();
        $accounts = $this->accounts($this->user);

        $this->deliverEvent('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliverEvent('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliverEvent('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame($books, $this->books());
        $this->assertSame($accounts, $this->accounts($this->user));
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'tutor', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- what leaving a company leaves alone ------------------------------------------------------

    public function test_a_tutor_who_leaves_a_company_keeps_every_lesson_and_no_learners_record_is_touched(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->screen($this->user);
        $profile = $this->makeTutor([], null, $this->user);
        $child = $this->child('Young Learner');
        $link = $this->linkGuardian($child);
        $booked = $this->lesson($profile, $child, 60 * 24);
        $live = $this->lesson($profile, $this->adult('Adult Learner'), -5);
        $done = $this->lesson($profile, $child, -60 * 24 * 7, ['status' => 'completed']);
        $room = Classroom::create(['tutor_session_id' => $live->id, 'room_key' => Str::random(24), 'status' => 'live', 'started_at' => now()]);
        $attempt = $this->openAttempt($child, 20);
        $this->infodotSays([]);
        $books = $this->books();
        $accounts = $this->accounts($this->user);

        $removals = $this->membershipRemovals(fn () => $this->deliverEvent('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']));

        $this->assertCount(1, $removals);
        $this->assertNull($this->role($team));
        $this->assertNull($this->user->fresh()->current_team_id);
        // Every other table, row for row: lessons, classrooms, attempts, age records, consents, guardian links, money.
        $this->assertSame($books, $this->books());
        // Every account but the tutor's is whole, and the tutor's differs only in the company they are working in.
        $this->assertSame($accounts, $this->accounts($this->user));
        $this->assertSame(['confirmed', 'confirmed', 'completed'], [$booked->fresh()->status, $live->fresh()->status, $done->fresh()->status]);
        $this->assertSame([$profile->id, $child->id], [$booked->fresh()->tutor_profile_id, $booked->fresh()->student_id]);
        $this->assertSame('approved', $profile->fresh()->status);
        $this->assertSame('live', $room->fresh()->status);
        $this->assertSame('active', $link->fresh()->status);
        $this->assertSame('in_progress', $attempt->fresh()->status);
        $this->assertSame(3, TutorSession::where('tutor_profile_id', $profile->id)->count());
    }

    public function test_a_learner_in_no_company_signs_in_and_nothing_of_theirs_is_changed(): void
    {
        $learner = $this->teen('Teen Learner');
        $learner->forceFill(['infodot_user_uuid' => self::COLLEAGUE])->save();
        $this->linkGuardian($learner);
        $this->infodotSays([], person: self::COLLEAGUE);
        // Their own workspace, already open (Jetstream opens it the first time the current team is read).
        $learner->switchTeam($learner->personalTeam());
        $workspace = $learner->fresh()->current_team_id;
        $books = $this->books();
        $accounts = $this->accounts($this->user);

        $this->afterSignIn($learner->fresh());

        $this->assertSame($books, $this->books());
        $this->assertSame($accounts, $this->accounts($this->user));
        $this->assertSame($workspace, $learner->fresh()->current_team_id);
        $this->assertSame(0, $learner->fresh()->teams()->count());
    }

    public function test_nothing_about_the_person_but_their_infodot_id_is_sent_to_infodot(): void
    {
        $child = $this->child('Young Learner');
        $child->forceFill(['infodot_user_uuid' => self::COLLEAGUE])->save();
        $this->infodotSays([], person: self::COLLEAGUE);

        $this->afterSignIn($child->fresh());

        $this->assertNotSame([], $this->hub->requests);
        foreach ($this->hub->requests as $request) {
            $sent = $request->url().' '.$request->body();
            $this->assertStringNotContainsString($child->email, $sent);
            $this->assertStringNotContainsString(rawurlencode($child->name), $sent);
            $this->assertStringNotContainsString($child->name, $sent);
            $this->assertSame('', (string) parse_url($request->url(), PHP_URL_QUERY));
            $this->assertContains($request->method(), ['GET']);
        }
        $paths = array_values(array_unique(array_map(fn ($request) => (string) parse_url($request->url(), PHP_URL_PATH), $this->hub->requests)));
        $this->assertContains('/api/connect/v1/people/'.self::COLLEAGUE.'/context', $paths);
    }
}
