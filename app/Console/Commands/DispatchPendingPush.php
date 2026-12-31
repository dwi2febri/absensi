<?php

namespace App\Console\Commands;

use App\Services\NotificationBroadcasts;
use App\Services\PublishedPayslipNotifications;
use App\Services\PushDelivery;
use Illuminate\Console\Command;

class DispatchPendingPush extends Command
{
    protected $signature = 'push:dispatch-pending';

    protected $description = 'Queue pending push deliveries without changing attendance or request transactions';

    public function handle(PushDelivery $push, NotificationBroadcasts $broadcasts): int
    {
        app(PublishedPayslipNotifications::class)->publish();
        $broadcasts->dispatchPending();
        $push->dispatchPending();

        return self::SUCCESS;
    }
}
