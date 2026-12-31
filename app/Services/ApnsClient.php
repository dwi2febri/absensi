<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ApnsClient
{
    /** @var array<string, int|string|bool|null> */
    private array $diagnostics = [];

    /** @return array<string, int|string|bool|null> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    public function __construct(private ApnsProviderToken $provider) {}

    /** @return array{sent: bool, invalid: bool, reason: ?string} */
    public function send(string $token, string $environment, string $deliveryId, int $notificationId, string $eventType = 'general'): array
    {
        $this->diagnostics = [];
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
        $decoded = json_decode($response->body(), true);
        $isJson = json_last_error() === JSON_ERROR_NONE;
        $server = strtolower($response->header('server'));
        $this->diagnostics = [
            'http_status' => $response->status(),
            'http_version' => $response->toPsrResponse()->getProtocolVersion(),
            'body_format' => $isJson ? 'json' : ($response->body() === '' ? 'empty' : 'non-json'),
            'apple_request_id_present' => (bool) preg_match('/\A[0-9a-f-]{36}\z/i', $response->header('apns-id')),
            'server_family' => str_contains($server, 'apple') || str_contains($server, 'apns') ? 'apple/apns'
                : (str_contains($server, 'nginx') ? 'nginx' : (str_contains($server, 'cloudflare') ? 'cloudflare' : 'other/unspecified')),
        ];
        if ($response->successful()) {
            return ['sent' => true, 'invalid' => false, 'reason' => null];
        }
        $reason = is_array($decoded) ? ($decoded['reason'] ?? null) : null;
        if (! $isJson) {
            $reason = 'NonJsonResponse';
        } elseif (! is_string($reason)) {
            $reason = 'MissingReason';
        }
        $rawReasonLength = is_string($reason) ? strlen($reason) : 0;
        $reason = ApnsFailureReason::normalize($reason);
        $this->diagnostics['reason_code'] = $reason;
        $this->diagnostics['reason_length'] = $rawReasonLength;
        if (in_array($reason, ['ExpiredProviderToken', 'InvalidProviderToken'], true)) {
            $this->provider->invalidate();
        }
        if ($response->status() === 429 || $response->serverError() || $reason === 'ExpiredProviderToken') {
            throw new RuntimeException('APNs temporarily unavailable (HTTP '.$response->status().').');
        }

        return ['sent' => false, 'invalid' => $response->status() === 410 || $reason === 'BadDeviceToken', 'reason' => ApnsFailureReason::code($response->status(), $reason)];
    }
}
