<?php

namespace App\Support\Logging;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * Emails a person when the app logs an error (EA audit O-02: nothing reached a person; the host has no monitoring). Off
 * until ALERT_EMAIL is set. At most one email per distinct error every 15 minutes and ten an hour in all, so a failing
 * page cannot flood the inbox; a failure to send is swallowed (and never logged again, which would loop).
 *
 * The email carries the error's class, message, file and line, the request path and the time. No request data,
 * session or user details.
 */
class AlertMailHandler extends AbstractProcessingHandler
{
    public const PER_ERROR_SECONDS = 900;

    public const PER_HOUR = 10;

    private static bool $sending = false;

    /** @param  list<string>|string  $to */
    public function __construct(private readonly array|string $to, int|string|Level $level = Level::Error)
    {
        parent::__construct($level, true);
    }

    protected function write(LogRecord $record): void
    {
        $recipients = array_values(array_filter(array_map('trim', is_array($this->to) ? $this->to : explode(',', $this->to))));
        if ($recipients === [] || self::$sending) {
            return;
        }

        $exception = $record->context['exception'] ?? null;
        $where = $exception instanceof Throwable ? $exception::class.' at '.basename($exception->getFile()).':'.$exception->getLine() : 'no exception';
        $fingerprint = sha1($record->level->getName().'|'.$where.'|'.mb_substr($record->message, 0, 120));

        try {
            if (! Cache::add('alert-mail:'.$fingerprint, 1, self::PER_ERROR_SECONDS)) {
                return;
            }
            $hourKey = 'alert-mail-hour:'.now()->format('YmdH');
            Cache::add($hourKey, 0, 3600);
            if ((int) Cache::increment($hourKey) > self::PER_HOUR) {
                return;
            }

            self::$sending = true;
            $app = (string) config('app.name', 'Dot.Tutor');
            $path = app()->runningInConsole() ? 'console' : '/'.ltrim((string) request()->path(), '/');
            Mail::raw(implode("\n", [
                "{$app} logged a {$record->level->getName()} at {$record->datetime->format('Y-m-d H:i:s T')}.",
                '',
                'Message: '.mb_substr($record->message, 0, 500),
                'Where: '.$where,
                'Request: '.$path,
                'Environment: '.app()->environment(),
                '',
                'The same error is emailed at most once every 15 minutes. Full detail: storage/logs on the host (server-logs workflow).',
            ]), fn ($message) => $message->to($recipients)->subject("[{$app}] {$record->level->getName()}: ".mb_substr($record->message, 0, 80)));
        } catch (Throwable) {
            // Alerting must never break the request or log about itself.
        } finally {
            self::$sending = false;
        }
    }
}
