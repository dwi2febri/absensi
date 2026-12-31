<?php

namespace App\Console\Commands;

use App\Jobs\SendPushNotification;
use App\Services\ApnsClient;
use App\Services\ApnsFailureReason;
use App\Services\ApnsProviderToken;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class DiagnoseApnsDelivery extends Command
{
    protected $signature = 'push:diagnose {delivery : ID satu pengiriman gagal untuk diuji langsung}';

    protected $description = 'Retry one failed delivery directly and print safe APNs transport diagnostics';

    public function handle(ApnsClient $client, ApnsProviderToken $provider): int
    {
        $id = (string) $this->argument('delivery');
        if (! ctype_digit($id) || ! config('services.apns.enabled')) {
            $this->error('Gunakan ID delivery gagal dan aktifkan APNs.');

            return self::FAILURE;
        }
        $delivery = DB::table('push_deliveries')->find((int) $id);
        if (! $delivery || $delivery->status !== 'failed' || $delivery->sent_at !== null) {
            $this->error('Hanya delivery gagal yang belum terkirim dapat diuji.');

            return self::FAILURE;
        }
        if (! DB::table('push_tokens')->where('id', $delivery->push_token_id)->where('provider', 'apns')->exists()) {
            $this->error('Perintah diagnosis ini khusus APNs iOS.');

            return self::FAILURE;
        }
        $environment = DB::table('push_tokens')->where('id', $delivery->push_token_id)->value('environment');
        $localError = null;
        try {
            $provider->invalidate();
            (new SendPushNotification((int) $id))->handle($client);
        } catch (Throwable) {
            $localError = 'LocalSigningOrTransportFailure';
            DB::table('push_deliveries')->where('id', (int) $id)->whereNull('sent_at')->where('status', 'pending')
                ->update(['status' => 'failed', 'failure_reason' => $localError, 'updated_at' => now()]);
        }
        $after = DB::table('push_deliveries')->find((int) $id);
        $code = ApnsFailureReason::safe($after?->failure_reason);
        $curl = function_exists('curl_version') ? curl_version() : [];
        $report = [
            'diagnostic_version' => 'apns-direct-v1',
            'delivery_id' => (int) $id,
            'server_utc' => now()->utc()->toIso8601String(),
            'environment' => in_array($environment, ['development', 'production'], true) ? $environment : 'invalid',
            'status' => $after?->status ?? 'removed',
            'failure_reason' => $code,
            'hint' => ApnsFailureReason::hint($code),
            'curl_http2_supported' => defined('CURL_VERSION_HTTP2') && (($curl['features'] ?? 0) & CURL_VERSION_HTTP2) !== 0,
            'proxy_environment_present' => (bool) (getenv('HTTPS_PROXY') || getenv('https_proxy') || getenv('ALL_PROXY') || getenv('all_proxy')),
            'local_error' => $localError,
            'response' => $client->diagnostics(),
        ];
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $after?->sent_at !== null ? self::SUCCESS : self::FAILURE;
    }
}
