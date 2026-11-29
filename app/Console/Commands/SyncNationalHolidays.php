<?php

namespace App\Console\Commands;

use App\Services\NationalHolidayService;
use Illuminate\Console\Command;

class SyncNationalHolidays extends Command
{
    protected $signature = 'holidays:sync {year?} {--force}';

    protected $description = 'Perbarui libur nasional tahun ini dan tahun berikutnya dengan sumber cadangan';

    public function handle(NationalHolidayService $service): int
    {
        $value = $this->argument('year');
        if ($value !== null && (! ctype_digit($value) || (int) $value < 2020 || (int) $value > 2100)) {
            $this->error('Tahun harus 2020-2100.');

            return self::FAILURE;
        }
        $current = (int) now('Asia/Jakarta')->year;
        $ok = true;
        foreach ($value ? [(int) $value] : [$current, $current + 1] as $year) {
            $result = $service->sync($year, (bool) $this->option('force'));
            $this->line($year.($result ? ': hari libur diperbarui/masih mutakhir.' : ': API belum tersedia. Data tersimpan dipertahankan.'));
            $ok = $ok && $result;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
