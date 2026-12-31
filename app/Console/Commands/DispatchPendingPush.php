<?php

namespace App\Console\Commands;

use App\Services\PushDelivery;
use Illuminate\Console\Command;

class DispatchPendingPush extends Command
{
    protected $signature = 'push:dispatch-pending';

    protected $description = 'Queue pending push deliveries without changing attendance or request transactions';

    public function handle(PushDelivery $push): int
    {
        $push->dispatchPending();

        return self::SUCCESS;
    }
}
