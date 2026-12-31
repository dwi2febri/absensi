<?php

namespace App\Jobs;

use App\Services\ApnsClient;
use App\Services\FcmClient;
use App\Services\NotificationBroadcasts;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendPushNotification implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $uniqueFor = 3600;

    public int $timeout = 30;

    public array $backoff = [15, 60, 180];

    public function __construct(public int $deliveryId) {}

    public function uniqueId(): string
    {
        return 'push-delivery-'.$this->deliveryId;
    }

    public function handle(ApnsClient $client): void
    {
        $delivery = DB::table('push_deliveries')->find($this->deliveryId);
        if (! $delivery || $delivery->sent_at) {
            return;
        }
        $notification = DB::table('notifications')->find($delivery->notification_id);
        $token = $notification ? DB::table('push_tokens')->where('id', $delivery->push_token_id)
            ->where('user_id', $notification->user_id)->where('token_hash', $delivery->token_hash)->first() : null;
        if ($token && ! config('services.'.$token->provider.'.enabled')) {
            return;
        }
        $valid = $token && DB::table('users')->where('id', $token->user_id)->where('active', true)->exists()
            && DB::table('personal_access_tokens')->where('id', $token->personal_access_token_id)
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists()
            && DB::table('employee_devices')->join('employees', 'employees.id', '=', 'employee_devices.employee_id')
                ->where('employees.user_id', $token->user_id)->where('employees.active', true)
                ->where('employee_devices.platform', $token->provider === 'fcm' ? 'android' : 'ios')->where('employee_devices.device_id', $token->device_id)->where('employee_devices.active', true)->exists();
        if (! $valid || ! app(NotificationBroadcasts::class)->visibleTo($notification, (int) $token->user_id)) {
            DB::table('push_deliveries')->where('id', $this->deliveryId)->update(['status' => 'cancelled', 'updated_at' => now()]);

            return;
        }
        $claimed = DB::table('push_deliveries')->where('id', $this->deliveryId)->whereNull('sent_at')
            ->where(fn ($q) => $q->whereIn('status', ['pending', 'failed'])->orWhere(fn ($lease) => $lease->where('status', 'processing')->where('processing_at', '<', now()->subMinutes(2))))
            ->update(['status' => 'processing', 'processing_at' => now(), 'updated_at' => now()]);
        if (! $claimed) {
            return;
        }
        try {
            $result = $token->provider === 'fcm'
                ? app(FcmClient::class)->send(Crypt::decryptString($token->token_encrypted), $notification->id, $notification->event_type ?? 'general')
                : $client->send(Crypt::decryptString($token->token_encrypted), $token->environment, $delivery->uuid, $notification->id, $notification->event_type ?? 'general');
            if ($result['invalid']) {
                DB::table('push_tokens')->where('id', $token->id)->where('token_hash', $token->token_hash)->delete();

                return;
            }
            DB::table('push_deliveries')->where('id', $this->deliveryId)->update([
                'status' => $result['sent'] ? 'sent' : 'failed', 'sent_at' => $result['sent'] ? now() : null,
                'failure_reason' => $result['reason'], 'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            DB::table('push_deliveries')->where('id', $this->deliveryId)->update(['status' => 'pending', 'updated_at' => now()]);
            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        DB::table('push_deliveries')->where('id', $this->deliveryId)->whereNull('sent_at')->update(['status' => 'failed', 'failure_reason' => 'RetriesExhausted', 'updated_at' => now()]);
    }
}
