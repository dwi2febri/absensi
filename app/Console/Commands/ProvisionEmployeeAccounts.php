<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Services\EmployeeAccountService;
use Illuminate\Console\Command;

class ProvisionEmployeeAccounts extends Command
{
    protected $signature = 'employees:provision-accounts {--apply}';

    protected $description = 'Siapkan akun pegawai dengan ID pegawai sebagai kata sandi awal tanpa menimpa akun yang sudah terhubung';

    public function handle(EmployeeAccountService $service): int
    {
        $query = Employee::where('active', true)->whereNull('user_id')->whereNotNull('nip');
        if (! $this->option('apply')) {
            $this->info($query->count().' pegawai belum memiliki akun. Gunakan --apply untuk membuat akun.');

            return self::SUCCESS;
        }
        $created = 0;
        $query->chunkById(50, function ($employees) use ($service, &$created): void {
            foreach ($employees as $employee) {
                $created += (int) $service->provision($employee);
            }
            $this->line($created.' akun pegawai disiapkan.');
        });

        return self::SUCCESS;
    }
}
