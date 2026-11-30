<?php

namespace App\Domain\Comms\Console;

use App\Domain\Comms\Models\NotificationDelivery;
use App\Domain\Comms\Models\PushSubscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Daily: deletes finished delivery records and old in-app notifications past the retention period, and long-revoked push subscriptions. */
class PruneCommand extends Command
{
    protected $signature = 'comms:prune';

    protected $description = 'Delete old notification delivery records and revoked push subscriptions (retention)';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('comms.delivery.retention_days', 120));
        $deliveries = NotificationDelivery::where('created_at', '<', $cutoff)
            ->whereIn('status', [NotificationDelivery::SENT, NotificationDelivery::FAILED, NotificationDelivery::SKIPPED])
            ->delete();
        $subscriptions = PushSubscription::whereNotNull('revoked_at')->where('revoked_at', '<', $cutoff)->delete();

        // In-app notifications (EA audit E-06): read ones go after the retention period, unread ones after twice that.
        $notifications = DB::table('notifications')
            ->where(fn ($q) => $q->whereNotNull('read_at')->where('created_at', '<', $cutoff))
            ->orWhere('created_at', '<', now()->subDays(2 * (int) config('comms.delivery.retention_days', 120)))
            ->delete();

        $this->info("Deleted {$deliveries} delivery records, {$notifications} old in-app notifications and {$subscriptions} revoked push subscriptions.");

        return self::SUCCESS;
    }
}
