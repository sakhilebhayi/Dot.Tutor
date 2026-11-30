<?php

namespace Tests\Feature\Ops;

use App\Http\Controllers\ReadinessController;
use App\Models\User;
use App\Support\Logging\AlertMailHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Monolog\Level;
use Monolog\Logger;
use RuntimeException;
use Tests\TestCase;

/** EA audit O-02: a readiness probe an outside monitor can watch, and errors that reach a person. */
class OperationalSignalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_ready_answers_ok_without_a_session_or_cookie(): void
    {
        $response = $this->get('/ready')->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('checks.database.ok', true);
        $response->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_ready_fails_when_deliveries_or_the_queue_stall(): void
    {
        $user = User::factory()->create();
        DB::table('comms_deliveries')->insert([
            'event_key' => Str::uuid()->toString(), 'user_id' => $user->id, 'channel' => 'email', 'category' => 'lessons', 'type' => 't',
            'status' => 'queued', 'attempts' => 1, 'next_attempt_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get('/ready')->assertStatus(503)->assertJsonPath('status', 'degraded')->assertJsonPath('checks.deliveries.ok', false);

        DB::table('comms_deliveries')->delete();
        DB::table('comms_deliveries')->insert([
            'event_key' => Str::uuid()->toString(), 'user_id' => $user->id, 'channel' => 'email', 'category' => 'lessons', 'type' => 't',
            'status' => 'failed', 'reason' => 'smtp_refused', 'attempts' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get('/ready')->assertStatus(503)->assertJsonPath('checks.deliveries.ok', false);

        DB::table('comms_deliveries')->delete();
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time() - ReadinessController::QUEUE_MAX_AGE - 60]);
        $this->get('/ready')->assertStatus(503)->assertJsonPath('checks.queue.ok', false);
    }

    public function test_errors_are_emailed_once_per_error_within_the_window_and_never_without_an_address(): void
    {
        config(['mail.default' => 'array']);
        $sent = fn () => Mail::mailer('array')->getSymfonyTransport()->messages()->count();
        $log = new Logger('t', [new AlertMailHandler('ops@example.test')]);

        $boom = new RuntimeException('boom'); // the same failure, thrown from the same place twice
        $log->error('Payment webhook failed', ['exception' => $boom]);
        $log->error('Payment webhook failed', ['exception' => $boom]);
        $log->warning('Only a warning');
        $this->assertSame(1, $sent());
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertSame('ops@example.test', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('RuntimeException at', $message->getTextBody());

        $log->error('A different failure', ['exception' => new RuntimeException('other')]);
        $this->assertSame(2, $sent());

        (new Logger('t', [new AlertMailHandler('')]))->error('No address configured');
        $this->assertSame(2, $sent());
    }

    public function test_the_alert_channel_joins_the_stack_only_when_an_address_is_set(): void
    {
        $this->assertNotContains('alert', config('logging.channels.stack.channels'));
        $this->assertSame(AlertMailHandler::class, config('logging.channels.alert.handler'));
        $this->assertSame(Level::Error->value, Logger::toMonologLevel(config('logging.channels.alert.level'))->value);
    }
}
