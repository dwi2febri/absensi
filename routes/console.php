<?php

use App\Models\User;
use App\Services\AnnualLeaveService;
use App\Services\SimpegService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

Artisan::command('hadir:admin {email} {--name=Admin SDM} {--local-setup}', function () {
    $email = $this->argument('email');
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('Email tidak valid.');

        return 1;
    }
    if (User::where('email', $email)->exists()) {
        $this->error('Email sudah digunakan.');

        return 1;
    }
    if ($this->option('local-setup') && ! app()->environment('local')) {
        $this->error('Opsi ini hanya untuk lingkungan local.');

        return 1;
    }
    $password = $this->option('local-setup') ? Str::password(20) : $this->secret('Kata sandi (min. 12 karakter)');
    if (strlen($password) < 12) {
        $this->error('Minimal 12 karakter.');

        return 1;
    }
    User::create(['name' => $this->option('name'), 'email' => $email, 'password' => $password, 'role' => 'super_admin']);
    if ($this->option('local-setup')) {
        Storage::disk('local')->put('setup-account.txt', "HADIR BKK Jateng — akun lokal\nEmail: ".$email."\nPassword: ".$password."\n");
    }
    $this->info('Admin dibuat.'.($this->option('local-setup') ? ' Kredensial: storage/app/private/setup-account.txt' : ''));
});
Artisan::command('simpeg:sync {--scheduled : Lewati jika mode API langsung aktif}', function (SimpegService $service) {
    try {
        $count = $service->sync(scheduled: $this->option('scheduled'));
        $this->info($count === null ? 'Mode API langsung aktif. Sinkronisasi terjadwal dilewati.' : $count.' pegawai disinkronkan.');
    } catch (Throwable $e) {
        $this->error('Sinkronisasi gagal. Periksa koneksi SIMPEG dan kesesuaian kode kantor.');
        $this->line(SimpegService::failureMessage($e));

        return 1;
    }
});
Schedule::command('simpeg:sync --scheduled')->everyMinute()->withoutOverlapping(30)->runInBackground();

Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::call(function () {
    $disk = Storage::disk('local');
    $cutoff = now()->subDay()->timestamp;
    foreach ($disk->directories('android-release-uploads') as $owner) {
        foreach ($disk->directories($owner) as $upload) {
            $files = $disk->files($upload);
            if (collect($files)->every(fn (string $path): bool => $disk->lastModified($path) < $cutoff)) {
                $disk->deleteDirectory($upload);
            }
        }
    }
})->daily();
Schedule::call(function () {
    DB::table('attendance_challenges')->where('expires_at', '<', now()->subDay())->delete();
})->daily();

Schedule::call(function () {
    $expired = DB::table('report_exports')->where('expires_at', '<', now())->get();
    foreach ($expired as $export) {
        if ($export->path) {
            Storage::disk('local')->delete($export->path);
        }
    }
    DB::table('report_exports')->where('expires_at', '<', now())->delete();
})->hourly();

Artisan::command('leave:initialize {year?}', function (AnnualLeaveService $service) {
    $value = $this->argument('year') ?? now('Asia/Jakarta')->format('Y');
    if (! ctype_digit((string) $value) || (int) $value < 2020 || (int) $value > 2100) {
        $this->error('Tahun harus antara 2020 dan 2100.');

        return 1;
    }
    $year = (int) $value;
    $created = $service->initializeYear($year);
    DB::table('audit_logs')->insert(['user_id' => null, 'action' => 'leave.annual_initialize', 'subject' => (string) $year, 'changes' => json_encode(['created' => $created, 'default_days' => 10]), 'created_at' => now(), 'updated_at' => now()]);
    $this->info($created.' saldo cuti dibuat untuk tahun '.$year.'. Saldo yang sudah ada tetap dipertahankan.');
});
Schedule::command('leave:initialize')->yearlyOn(1, 1, '00:05')->timezone('Asia/Jakarta')->withoutOverlapping();

Schedule::command('holidays:sync')->dailyAt('04:15')->timezone('Asia/Jakarta')->withoutOverlapping();

Schedule::command('push:dispatch-pending')->everyMinute()->withoutOverlapping(5)->when(fn () => (bool) config('services.apns.enabled'));
