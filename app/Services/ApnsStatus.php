<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ApnsStatus
{
    /** @return array<string, mixed> */
    public function summary(): array
    {
        $tablesReady = Schema::hasTable('push_tokens') && Schema::hasTable('push_deliveries');
        $connection = (string) config('services.apns.queue_connection');
        $driver = config('queue.connections.'.$connection.'.driver');
        $keyPath = config('services.apns.key_path');
        $counts = $tablesReady ? DB::table('push_deliveries')->whereIn('push_token_id', DB::table('push_tokens')->select('id')->where('provider', 'apns'))->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all() : [];

        return [
            'enabled' => (bool) config('services.apns.enabled'),
            'tables_ready' => $tablesReady,
            'key_readable' => is_string($keyPath) && is_file($keyPath) && is_readable($keyPath),
            'credentials_set' => (bool) (config('services.apns.key_id') && config('services.apns.team_id')),
            'bundle_id' => config('services.apns.bundle_id'),
            'queue_connection' => $connection,
            'queue_async' => in_array($driver, ['database', 'redis', 'sqs', 'beanstalkd'], true),
            'devices' => $tablesReady ? DB::table('push_tokens')->where('provider', 'apns')->count() : 0,
            'counts' => array_map('intval', $counts),
            'recent' => $tablesReady ? DB::table('push_deliveries')->whereIn('push_token_id', DB::table('push_tokens')->select('id')->where('provider', 'apns'))->orderByDesc('id')->limit(25)
                ->get(['id', 'status', 'failure_reason', 'created_at', 'sent_at'])->map(fn ($delivery): array => [
                    'id' => $delivery->id, 'status' => $delivery->status,
                    'failure_reason' => ApnsFailureReason::safe($delivery->failure_reason),
                    'failure_hint' => ApnsFailureReason::hint($delivery->failure_reason),
                    'created_at' => $this->wib($delivery->created_at), 'sent_at' => $this->wib($delivery->sent_at),
                ])->all() : [],
        ];
    }

    private function wib(?string $timestamp): ?string
    {
        return $timestamp !== null ? CarbonImmutable::parse($timestamp, 'UTC')->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s') : null;
    }
}
