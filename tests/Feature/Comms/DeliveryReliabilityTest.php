<?php

namespace Tests\Feature\Comms;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** EA audit E-05 (failed deliveries are visible) and E-06 (in-app notifications have a retention period). */
class DeliveryReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private function delivery(User $user, string $status, array $extra = []): void
    {
        DB::table('comms_deliveries')->insert(array_merge([
            'event_key' => Str::uuid()->toString(), 'user_id' => $user->id, 'channel' => 'email', 'category' => 'lessons',
            'type' => 'test', 'status' => $status, 'attempts' => 5, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    public function test_preflight_reports_failed_and_overdue_deliveries(): void
    {
        $user = User::factory()->create();

        $this->artisan('tutor:preflight')->expectsOutputToContain('none failed in the last 24 hours, none stuck');

        $this->delivery($user, 'failed', ['reason' => 'smtp_refused']);
        $this->delivery($user, 'queued', ['next_attempt_at' => now()->subHour()]);
        $this->artisan('tutor:preflight')->expectsOutputToContain('1 gave up in the last 24 hours, 1 overdue by more than 30 minutes');
    }

    public function test_prune_removes_old_read_and_very_old_unread_in_app_notifications(): void
    {
        $user = User::factory()->create();
        $note = fn (?string $readAt, $createdAt) => DB::table('notifications')->insert([
            'id' => Str::uuid()->toString(), 'type' => 'test', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
            'data' => '{}', 'read_at' => $readAt, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        $note(now()->subDays(130)->toDateTimeString(), now()->subDays(130)); // read, past retention: goes
        $note(null, now()->subDays(130));                                     // unread, within twice retention: stays
        $note(null, now()->subDays(250));                                     // unread, past twice retention: goes
        $note(now()->toDateTimeString(), now()->subDay());                    // recent: stays

        $this->artisan('comms:prune')->expectsOutputToContain('2 old in-app notifications')->assertSuccessful();
        $this->assertSame(2, DB::table('notifications')->count());
    }

    public function test_preflight_names_the_sqlite_concurrency_settings_and_shared_drivers(): void
    {
        // EA audit P-02/P-03: the check reads SQLite's own settings.
        if (config('database.default') !== 'sqlite') {
            $this->markTestSkipped('SQLite only.');
        }
        config(['session.driver' => 'database', 'cache.default' => 'file']);

        $this->artisan('tutor:preflight')
            ->expectsOutputToContain('Set DB_JOURNAL_MODE=wal and DB_TRANSACTION_MODE=IMMEDIATE')
            ->expectsOutputToContain('SESSION_DRIVER=database puts them on the SQLite file');
    }
}
