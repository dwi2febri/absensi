<?php

namespace App\Services;

use App\Jobs\SendPushNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PushDelivery
{
    public function enabled(): bool
    {
        return config('services.apns.enabled') || config('services.fcm.enabled');
    }

    public function schedule(int $notificationId): void
    {
        if (! $this->enabled()) {
            return;
        }
        DB::afterCommit(function () use ($notificationId): void {
            try {
                $this->enqueue($notificationId);
                $this->dispatchPending($notificationId);
            } catch (Throwable) {
                try {
                    Log::warning('Push delivery deferred; the primary transaction remains successful.', ['notification_id' => $notificationId]);
                } catch (Throwable) {
                }
            }
        });
    }

    public function enqueue(int $notificationId): void
    {
        if (! $this->enabled()) {
            return;
        }
        $notification = DB::table('notifications')->find($notificationId);
        if (! $notification) {
            return;
        }
        DB::table('push_tokens')->where('user_id', $notification->user_id)->whereIn('provider', array_keys(array_filter(['apns' => config('services.apns.enabled'), 'fcm' => config('services.fcm.enabled')])))->orderBy('id')->chunkById(100, function ($tokens) use ($notificationId): void {
            foreach ($tokens as $token) {
                DB::table('push_deliveries')->insertOrIgnore([
                    'uuid' => (string) Str::uuid(), 'notification_id' => $notificationId,
                    'push_token_id' => $token->id, 'token_hash' => $token->token_hash,
                    'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);

            }
        });
        DB::table('notifications')->where('id', $notificationId)->whereNotNull('push_requested_at')->update(['push_prepared_at' => now()]);
    }

    public function dispatchPending(?int $notificationId = null): void
    {
        if (! $this->enabled()) {
            return;
        }
        $connection = config('services.apns.queue_connection');
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
            throw new \RuntimeException('APNs requires an asynchronous queue connection.');
        }
        if ($notificationId === null) {
            DB::table('notifications')->whereNotNull('push_requested_at')->whereNull('push_prepared_at')
                ->orderBy('id')->limit(500)->get(['id'])->each(function ($notification): void {
                    $this->enqueue((int) $notification->id);
                });
        }
        DB::table('push_deliveries')->whereIn('push_token_id', DB::table('push_tokens')->select('id')
            ->whereIn('provider', array_keys(array_filter(['apns' => config('services.apns.enabled'), 'fcm' => config('services.fcm.enabled')]))))->whereNull('sent_at')
            ->when($notificationId !== null, fn ($query) => $query->where('notification_id', $notificationId))
            ->where(fn ($query) => $query->where('status', 'pending')->orWhere(fn ($lease) => $lease->where('status', 'processing')->where('processing_at', '<', now()->subMinutes(2))))
            ->orderBy('id')->limit(500)->get(['id'])->each(function ($delivery) use ($connection): void {
                SendPushNotification::dispatch((int) $delivery->id)->onConnection($connection)->onQueue('push')->afterCommit();
            });
    }
}
