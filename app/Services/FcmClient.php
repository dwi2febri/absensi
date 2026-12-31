<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class FcmClient
{
    public function __construct(private FcmAccessToken $provider) {}

    /** @return array{sent: bool, invalid: bool, reason: ?string} */
    public function send(string $token, int $notificationId, string $eventType = 'general'): array
    {
        $project = (string) config('services.fcm.project_id');
        if (! preg_match('/\A[a-z][a-z0-9-]{4,62}\z/', $project)) {
            throw new RuntimeException('FCM project is not configured.');
        }
        $alert = app(ActivityNotifications::class)->alert($eventType);
        try {
            $response = Http::withToken($this->provider->token())->acceptJson()->connectTimeout(5)->timeout(15)
                ->post('https://fcm.googleapis.com/v1/projects/'.$project.'/messages:send', ['message' => [
                    'token' => $token, 'android' => ['priority' => 'HIGH', 'ttl' => '3600s'],
                    'data' => ['notification_id' => (string) $notificationId, 'event_type' => $eventType,
                        'title' => $alert['title'], 'body' => $alert['body']],
                ]]);
        } catch (Throwable) {
            throw new RuntimeException('FCM transport or authentication unavailable.');
        }
        if ($response->successful() && is_string($response->json('name'))) {
            return ['sent' => true, 'invalid' => false, 'reason' => null];
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new RuntimeException('FCM temporarily unavailable.');
        }
        $reason = null;
        foreach ((array) $response->json('error.details', []) as $detail) {
            if (is_array($detail) && ($detail['@type'] ?? '') === 'type.googleapis.com/google.firebase.fcm.v1.FcmError') {
                $reason = $detail['errorCode'] ?? null;
            }
        }
        $known = ['UNREGISTERED', 'SENDER_ID_MISMATCH', 'INVALID_ARGUMENT', 'THIRD_PARTY_AUTH_ERROR'];

        return ['sent' => false, 'invalid' => $reason === 'UNREGISTERED',
            'reason' => in_array($reason, $known, true) ? 'FCM:'.$reason : 'FCMHTTP'.$response->status()];
    }
}
