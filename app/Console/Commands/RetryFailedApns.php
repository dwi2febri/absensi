<?php

namespace App\Console\Commands;

use App\Jobs\SendPushNotification;
use App\Services\ApnsProviderToken;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RetryFailedApns extends Command
{
    protected $signature = 'push:retry-failed {delivery : ID satu pengiriman APNs yang gagal}';

    protected $description = 'Queue one failed APNs delivery using fresh provider authentication';

    public function handle(ApnsProviderToken $provider): int
    {
        $id = (string) $this->argument('delivery');
        $connection = config('services.apns.queue_connection');
        if (! ctype_digit($id) || ! config('services.apns.enabled')
            || ! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
            $this->error('Gunakan ID delivery yang valid, APNS_ENABLED=true, dan antrean asinkron.');

            return self::FAILURE;
        }
        $delivery = DB::table('push_deliveries')->find((int) $id);
        if (! $delivery || $delivery->status !== 'failed' || $delivery->sent_at !== null) {
            $this->error('Hanya satu delivery berstatus gagal dan belum terkirim yang dapat diulang.');

            return self::FAILURE;
        }
        $provider->invalidate();
        SendPushNotification::dispatch((int) $id)->onConnection($connection)->onQueue('push');
        $this->info('Delivery #'.$id.' dijadwalkan ulang. Jalankan worker push dan periksa riwayat APNs untuk hasilnya.');

        return self::SUCCESS;
    }
}
