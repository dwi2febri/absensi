<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ApnsClient
{
    public function __construct(private ApnsProviderToken $provider) {}

    /** @return array{sent: bool, invalid: bool, reason: ?string} */
    public function send(string $token, string $environment, string $deliveryId, int $notificationId, string $eventType = 'general'): array
    {
        $alert = app(ActivityNotifications::class)->alert($eventType);
        $host = $environment === 'production' ? 'api.push.apple.com' : 'api.sandbox.push.apple.com';
        try {
            $response = Http::withOptions(['version' => '2.0'])->withToken($this->provider->token())
                ->withHeaders([
                    'apns-topic' => config('services.apns.bundle_id'), 'apns-push-type' => 'alert',
                    'apns-priority' => '10', 'apns-id' => $deliveryId, 'apns-collapse-id' => $deliveryId,
                ])->connectTimeout(3)->timeout(10)->post('https://'.$host.'/3/device/'.$token, [
                    'aps' => ['alert' => $alert, 'sound' => 'default'],
                    'notification_id' => (string) $notificationId, 'event_type' => $eventType,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('APNs connection unavailable.');
        }
        if ($response->successful()) {
            return ['sent' => true, 'invalid' => false, 'reason' => null];
        }
        $reason = $response->json('reason');
        if (in_array($reason, ['ExpiredProviderToken', 'InvalidProviderToken'], true)) {
            $this->provider->invalidate();
        }
        if ($response->status() === 429 || $response->serverError() || $reason === 'ExpiredProviderToken') {
            throw new RuntimeException('APNs temporarily unavailable (HTTP '.$response->status().').');
        }

        return ['sent' => false, 'invalid' => $response->status() === 410 || $reason === 'BadDeviceToken', 'reason' => ApnsFailureReason::code($response->status(), $reason)];
    }
}
