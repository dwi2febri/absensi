<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class FcmStatus
{
    /** @return array<string, mixed> */
    public function summary(): array
    {
        $tablesReady = Schema::hasTable('push_tokens') && Schema::hasTable('push_deliveries') && Schema::hasColumn('push_tokens', 'provider');
        $connection = (string) config('services.apns.queue_connection');
        $driver = config('queue.connections.'.$connection.'.driver');
        $path = realpath((string) config('services.fcm.credentials_path'));
        $public = realpath(public_path());
        $readable = $path && is_file($path) && is_readable($path) && filesize($path) <= 65536
            && ! ($public && str_starts_with(str_replace('\\', '/', $path), rtrim(str_replace('\\', '/', $public), '/').'/'));
        $credentialsSet = false;
        if ($readable) {
            try {
                $credentials = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $credentialsSet = ($credentials['type'] ?? '') === 'service_account'
                    && ($credentials['project_id'] ?? '') === config('services.fcm.project_id')
                    && filter_var($credentials['client_email'] ?? '', FILTER_VALIDATE_EMAIL) !== false
                    && is_string($credentials['private_key'] ?? null) && $credentials['private_key'] !== '';
            } catch (Throwable) {
                $credentialsSet = false;
            }
        }
        $deliveries = $tablesReady ? DB::table('push_deliveries')->whereIn('push_token_id',
            DB::table('push_tokens')->select('id')->where('provider', 'fcm')) : null;
        $counts = $deliveries ? (clone $deliveries)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all() : [];

        return [
            'enabled' => (bool) config('services.fcm.enabled'), 'tables_ready' => $tablesReady,
            'key_readable' => (bool) $readable, 'credentials_set' => $credentialsSet,
            'project_id' => (string) config('services.fcm.project_id'),
            'queue_connection' => $connection, 'queue_async' => in_array($driver, ['database', 'redis', 'sqs', 'beanstalkd'], true),
            'devices' => $tablesReady ? DB::table('push_tokens')->where('provider', 'fcm')->count() : 0,
            'counts' => array_map('intval', $counts),
            'recent' => $deliveries ? (clone $deliveries)->orderByDesc('id')->limit(25)
                ->get(['id', 'status', 'failure_reason', 'created_at', 'sent_at'])->map(function ($delivery): array {
                    $reason = $this->safeReason($delivery->failure_reason, $delivery->status);

                    return ['id' => $delivery->id, 'status' => $delivery->status, 'failure_reason' => $reason,
                        'failure_hint' => $this->hint($reason),
                        'created_at' => $this->wib($delivery->created_at), 'sent_at' => $this->wib($delivery->sent_at)];
                })->all() : [],
        ];
    }

    private function safeReason(?string $reason, string $status): ?string
    {
        $known = ['FCM:UNREGISTERED', 'FCM:SENDER_ID_MISMATCH', 'FCM:INVALID_ARGUMENT', 'FCM:THIRD_PARTY_AUTH_ERROR', 'RetriesExhausted'];
        if (in_array($reason, $known, true) || (is_string($reason) && preg_match('/\AFCMHTTP(?:400|401|403|404|429|500|502|503|504)\z/', $reason))) {
            return $reason;
        }

        return $status === 'failed' ? 'FCM:UnknownFailure' : null;
    }

    private function hint(?string $reason): ?string
    {
        return match ($reason) {
            'FCM:UNREGISTERED' => 'Token perangkat tidak berlaku. Buka kembali APK untuk mendaftarkan token terbaru.',
            'FCM:SENDER_ID_MISMATCH' => 'Project Firebase pada APK dan kredensial server harus sama.',
            'FCM:INVALID_ARGUMENT', 'FCMHTTP400' => 'Periksa format token dan payload FCM.',
            'FCM:THIRD_PARTY_AUTH_ERROR', 'FCMHTTP401' => 'Periksa service account dan autentikasi Google pada server.',
            'FCMHTTP403' => 'Periksa izin service account dan aktivasi Firebase Cloud Messaging API pada project.',
            'FCMHTTP404' => 'Periksa Project ID serta status token perangkat.',
            'FCMHTTP429', 'FCMHTTP500', 'FCMHTTP502', 'FCMHTTP503', 'FCMHTTP504' => 'Layanan FCM sementara dibatasi atau bermasalah. Periksa antrean pengiriman ulang.',
            'RetriesExhausted' => 'Batas percobaan pengiriman habis. Periksa kredensial, koneksi server, dan log worker secara privat.',
            'FCM:UnknownFailure' => 'Alasan gagal belum tersedia. Periksa konfigurasi FCM dan log worker secara privat.',
            default => null,
        };
    }

    private function wib(?string $timestamp): ?string
    {
        return $timestamp !== null ? CarbonImmutable::parse($timestamp, 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s') : null;
    }
}
