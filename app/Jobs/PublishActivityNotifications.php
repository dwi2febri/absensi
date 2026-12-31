<?php

namespace App\Jobs;

use App\Services\NotificationBroadcasts;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PublishActivityNotifications implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $uniqueFor = 60;

    public int $timeout = 30;

    public array $backoff = [15, 60, 180];

    public function __construct(public int $publicationId) {}

    public function uniqueId(): string
    {
        return 'notification-publication-'.$this->publicationId;
    }

    public function handle(NotificationBroadcasts $broadcasts): void
    {
        $deadline = microtime(true) + 15;
        do {
            $more = $broadcasts->processBatch($this->publicationId);
        } while ($more && microtime(true) < $deadline);
    }
}
