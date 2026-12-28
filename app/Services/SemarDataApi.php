<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Arr;

class SemarDataApi
{
    public const ABILITY = 'reports:attendance-breakdown:read';

    public const TOKEN_PREFIX = 'semar-data:';

    public const MAX_RANGE_DAYS = 93;

    public function documentation(User $user): array
    {
        $period = AttendanceBreakdown::period([]);
        $legend = AttendanceBreakdown::legend();

        return [
            'endpoint' => route('api.attendance-breakdown'), 'tokenUrl' => route('api-docs.tokens.store'),
            'defaultMonth' => $period['period_month'], 'cutoffDay' => $period['cutoff_day'],
            'ability' => self::ABILITY, 'maxRangeDays' => self::MAX_RANGE_DAYS, 'legend' => $legend,
            'canManageTokens' => Access::admin($user),
            'tokens' => Access::admin($user) ? $user->tokens()->where('name', 'like', self::TOKEN_PREFIX.'%')->latest('id')
                ->get(['id', 'name', 'created_at', 'last_used_at', 'expires_at'])
                ->map(fn ($token) => ['id' => $token->id, 'name' => substr($token->name, strlen(self::TOKEN_PREFIX)), 'created_at' => $token->created_at, 'last_used_at' => $token->last_used_at, 'expires_at' => $token->expires_at, 'revoke_url' => route('api-docs.tokens.destroy', $token->id)]) : [],
            'parameters' => [
                'period_mode' => ['month | range', 'Default month. Pilih range untuk rentang tanggal khusus.'],
                'period_month' => ['YYYY-MM', 'Bulan rekap cutoff, misalnya 2027-01. Default bulan rekap berjalan.'],
                'from' => ['YYYY-MM-DD', 'Wajib saat period_mode=range. Tanggal awal, inklusif.'],
                'to' => ['YYYY-MM-DD', 'Wajib saat period_mode=range. Tanggal akhir, inklusif. Maksimal '.self::MAX_RANGE_DAYS.' hari.'],
                'branch_id' => ['integer', 'ID cabang. Untuk KP/KW gunakan negatif ID kantor, sama dengan filter laporan admin.'],
                'office_id' => ['integer', 'Filter ID kantor dalam cakupan akun pemilik token.'],
                'employee_id' => ['integer', 'Filter ID pegawai. Data tetap dibatasi cakupan kantor.'],
                'work_unit' => ['string', 'Filter unit kerja sesuai nama unit di SEMAR.'],
                'q' => ['string', 'Pencarian nama pegawai, maksimal 100 karakter.'],
                'breakdown_code' => ['string', 'Kode pada legenda, termasuk - untuk pegawai yang memiliki hari tanpa kode.'],
                'breakdown_codes' => ['all | single', 'Default all. all dapat menghasilkan H/LI; single memakai satu kode utama per hari.'],
                'page' => ['integer', 'Nomor halaman mulai dari 1.'],
                'per_page' => ['integer', 'Jumlah pegawai per halaman, default 50, maksimal 100.'],
            ],
            'sampleResponse' => [
                'data' => [$this->row(['employee_id' => 1, 'nip' => '000-001', 'name' => 'Pegawai Contoh', 'office_name' => 'Kantor Contoh', 'work_unit' => 'Unit Contoh', 'position' => 'Staf', 'job_level' => 'Staf', 'employee_status' => 'Aktif', 'phone' => null, 'email' => null, 'work_days' => 2, 'attendance_days' => 1, 'unrecorded' => 1, 'daily_codes' => ['2026-12-21' => 'H']], ['2026-12-21', '2026-12-22'])],
                'meta' => ['timezone' => 'Asia/Jakarta', 'period' => ['mode' => 'range', 'month' => null, 'from' => '2026-12-21', 'to' => '2026-12-22', 'cutoff_day' => null], 'dates' => ['2026-12-21', '2026-12-22'], 'legend' => $legend, 'pagination' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'total' => 1]],
                'links' => ['first' => route('api.attendance-breakdown', ['period_mode' => 'range', 'from' => '2026-12-21', 'to' => '2026-12-22', 'page' => 1]), 'last' => route('api.attendance-breakdown', ['period_mode' => 'range', 'from' => '2026-12-21', 'to' => '2026-12-22', 'page' => 1]), 'prev' => null, 'next' => null],
            ],
        ];
    }

    /** @param list<string> $dates */
    public function row(array $row, array $dates): array
    {
        $identity = Arr::only($row, ['employee_id', ...array_keys(AttendanceBreakdown::IDENTITY)]);
        $totals = [];
        foreach ([...ReportService::RECAP_METRICS, 'holidays', 'days_off'] as $metric) {
            $totals[$metric] = (int) ($row[$metric] ?? 0);
        }
        $codes = [];
        foreach ($dates as $date) {
            $codes[$date] = $row['daily_codes'][$date] ?? '-';
        }

        return [...$identity, 'daily_codes' => $codes, 'totals' => $totals];
    }
}
