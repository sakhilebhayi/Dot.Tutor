<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * GET /ready (EA audit O-02): what /up cannot see. /up says PHP answers; this says the app can do its work: the
 * database answers, the every-minute scheduler ran recently, the queue is draining and notification deliveries are not
 * piling up. An outside uptime monitor pointed here alerts a person when cron silently stops (the host has no
 * monitoring of its own). 503 on any failed check. Names and timings only, no data.
 */
class ReadinessController extends Controller
{
    public const SCHEDULER_MAX_AGE = 300;

    public const QUEUE_MAX_AGE = 900;

    public const DELIVERY_OVERDUE_MINUTES = 30;

    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->database(),
            'scheduler' => $this->scheduler(),
            'queue' => $this->queue(),
            'deliveries' => $this->deliveries(),
        ];
        $ok = collect($checks)->every(fn (array $check) => $check['ok']);

        return response()->json(['status' => $ok ? 'ok' : 'degraded', 'checks' => $checks], $ok ? 200 : 503)
            ->header('Cache-Control', 'no-store, private');
    }

    /** @return array{ok: bool, detail: string} */
    private function database(): array
    {
        try {
            DB::select('select 1');

            return ['ok' => true, 'detail' => 'answers'];
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => 'unreachable ('.class_basename($e).')'];
        }
    }

    /** @return array{ok: bool, detail: string} */
    private function scheduler(): array
    {
        if (! app()->environment('production')) {
            return ['ok' => true, 'detail' => 'not checked outside production'];
        }
        $log = storage_path('logs/cron-scheduler.log');
        $age = is_file($log) ? time() - (int) filemtime($log) : null;

        return $age !== null && $age <= self::SCHEDULER_MAX_AGE
            ? ['ok' => true, 'detail' => "last run {$age} s ago"]
            : ['ok' => false, 'detail' => $age === null ? 'never ran' : "last run {$age} s ago"];
    }

    /** @return array{ok: bool, detail: string} */
    private function queue(): array
    {
        if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
            return ['ok' => true, 'detail' => 'not a database queue'];
        }
        $oldest = DB::table('jobs')->min('created_at');
        $age = $oldest !== null ? time() - (int) $oldest : 0;

        return $age <= self::QUEUE_MAX_AGE
            ? ['ok' => true, 'detail' => $oldest === null ? 'empty' : "oldest job {$age} s"]
            : ['ok' => false, 'detail' => "oldest job {$age} s: the worker is not draining"];
    }

    /** @return array{ok: bool, detail: string} */
    private function deliveries(): array
    {
        if (! Schema::hasTable('comms_deliveries')) {
            return ['ok' => true, 'detail' => 'no ledger'];
        }
        $overdue = DB::table('comms_deliveries')->where('status', 'queued')->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<', now()->subMinutes(self::DELIVERY_OVERDUE_MINUTES))->count();
        // EA-9 N-06: deliveries that gave up count too, or a broken mail server would only ever show as "not overdue".
        $failed = DB::table('comms_deliveries')->where('status', 'failed')->where('updated_at', '>=', now()->subHour())->count();

        return $overdue === 0 && $failed === 0
            ? ['ok' => true, 'detail' => 'none overdue, none failed in the last hour']
            : ['ok' => false, 'detail' => "{$overdue} overdue by more than ".self::DELIVERY_OVERDUE_MINUTES." min, {$failed} failed in the last hour"];
    }
}
