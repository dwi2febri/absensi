<?php

namespace App\Console\Commands;

use App\Services\AdminAccessSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('admin:provision-offices')]
#[Description('Buat akun admin kantor cabang dan wilayah tanpa mengubah akun yang sudah ada')]
class ProvisionOfficeAdmins extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(AdminAccessSettings $settings): int
    {
        $result = $settings->provisionOfficeAdmins('bkkjtg123');
        $this->info($result['created'].' akun dibuat; '.$result['skipped'].' akun sudah ada dan dilewati.');

        return self::SUCCESS;
    }
}
