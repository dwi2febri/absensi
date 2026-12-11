<?php

namespace App\Console\Commands;

use App\Models\AttendanceSession;
use App\Services\AttendanceService;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

#[Signature('attendance:recalculate-lateness {--from= : Tanggal awal YYYY-MM-DD, default hari ini WIB} {--to= : Tanggal akhir YYYY-MM-DD, default tanggal awal} {--apply : Simpan perhitungan, tanpa opsi ini hanya pratinjau}')]
#[Description('Hitung ulang status terlambat berdasarkan menit tanpa mengubah waktu asli absensi')]
class RecalculateAttendanceLateness extends Command
{
    public function handle(): int
    {
        $from = $this->option('from') ?? CarbonImmutable::today('Asia/Jakarta')->toDateString();
        $to = $this->option('to') ?? $from;
        $validator = Validator::make(['from' => $from, 'to' => $to], [
            'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::INVALID;
        }
        $apply = (bool) $this->option('apply');
        $changed = 0;
        $skipped = 0;
        AttendanceSession::query()->whereBetween('work_date', [$from, $to])->whereNotNull('check_in_at')
            ->whereIn('status', ['hadir', 'terlambat'])->chunkById(200, function (Collection $sessions) use ($apply, &$changed, &$skipped): void {
                foreach ($sessions as $session) {
                    $result = $apply ? DB::transaction(fn (): ?bool => $this->recalculate(AttendanceSession::query()->lockForUpdate()->findOrFail($session->id), true))
                        : $this->recalculate($session, false);
                    $changed += (int) ($result === true);
                    $skipped += (int) ($result === null);
                }
            });
        $this->info(($apply ? 'Diperbarui: ' : 'Pratinjau perubahan: ').$changed.' catatan ('.$from.' s.d. '.$to.').');
        if ($skipped > 0) {
            $this->warn('Dilewati: '.$skipped.' catatan dengan jadwal tidak lengkap atau status berubah.');
        }
        if (! $apply) {
            $this->comment('Belum ada data diubah. Tambahkan --apply untuk menyimpan hasil.');
        }

        return self::SUCCESS;
    }

    private function recalculate(AttendanceSession $session, bool $apply): ?bool
    {
        $schedule = $session->schedule_snapshot ?? [];
        if (! empty($schedule['flexible']) || ! $session->check_in_at || ! in_array($session->status, ['hadir', 'terlambat'], true) || ! is_string($schedule['start'] ?? null) || trim($schedule['start']) === '') {
            return null;
        }
        try {
            $start = CarbonImmutable::parse($schedule['start']);
        } catch (InvalidFormatException) {
            return null;
        }
        $late = AttendanceService::lateMinutes($start, $session->check_in_at, (int) ($schedule['grace_minutes'] ?? 0));
        $status = $late > 0 ? 'terlambat' : 'hadir';
        if ((int) $session->late_minutes === $late && $session->status === $status) {
            return false;
        }
        if ($apply) {
            $session->update(['late_minutes' => $late, 'status' => $status]);
        }

        return true;
    }
}
