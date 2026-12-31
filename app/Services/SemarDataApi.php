<?php

namespace App\Services;

use App\Models\Office;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class SemarDataApi
{
    public const ABILITY = 'reports:attendance-breakdown:read';

    public const DASHBOARD_ABILITY = 'reports:dashboard:read';

    public const TOKEN_PREFIX = 'semar-data:';

    public const MAX_RANGE_DAYS = 93;

    public function requestsPerMinute(): int
    {
        $stored = DB::table('application_settings')->where('key', 'semar_data_api')->value('value');
        $settings = $stored ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : [];

        return max(1, min(10000, (int) ($settings['requests_per_minute'] ?? 30)));
    }

    public function saveRequestsPerMinute(User $actor, int $limit): void
    {
        DB::transaction(function () use ($actor, $limit): void {
            DB::table('application_settings')->updateOrInsert(['key' => 'semar_data_api'], [
                'value' => json_encode(['requests_per_minute' => $limit], JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
            Access::audit($actor, 'data-api.rate_limit_updated', 'semar_data_api', ['requests_per_minute' => $limit]);
        });
    }

    public function documentation(User $user): array
    {
        $period = AttendanceBreakdown::period([]);
        $legend = AttendanceBreakdown::legend();

        $documentation = [
            'internalApi' => app(InternalApiDocumentation::class)->documentation(),
            'offices' => Access::scope(Office::query(), $user, 'id')->orderBy('name')->get(['id', 'code', 'name']),
            'rateLimit' => $this->requestsPerMinute(),
            'canConfigureRateLimit' => Access::admin($user) && Access::global($user),
            'rateLimitUrl' => route('api-docs.rate-limit.update'),
            'endpoint' => route('api.attendance-breakdown'), 'tokenUrl' => route('api-docs.tokens.store'),
            'dashboard' => [
                'endpoint' => route('api.dashboard'), 'defaultDate' => today('Asia/Jakarta')->toDateString(),
                'parameters' => [
                    'date' => ['YYYY-MM-DD', 'Tanggal acuan. Default hari ini dalam WIB. Komposisi kehadiran dan tabel cabang memakai tanggal ini.'],
                    'chart_period' => ['daily | monthly | yearly', 'Default daily, 7 hari terakhir. monthly dari awal bulan sampai date. yearly dari awal tahun sampai date, tren dijumlah per bulan.'],
                    'branch_id' => ['integer', 'ID cabang, atau negatif ID kantor untuk KP/KW. Mengikuti cakupan akun.'],
                    'office_id' => ['integer', 'ID kantor dalam cakupan akun pemilik token.'],
                ],
                'sampleResponse' => [
                    'data' => [
                        'attendance_composition' => ['total' => 10, 'present_percentage' => 80, 'items' => [['key' => 'on_time', 'label' => 'Hadir tepat waktu', 'count' => 7, 'percentage' => 70], ['key' => 'late', 'label' => 'Terlambat', 'count' => 1, 'percentage' => 10], ['key' => 'leave', 'label' => 'Cuti / sakit / izin', 'count' => 1, 'percentage' => 10], ['key' => 'missing', 'label' => 'Belum absen', 'count' => 1, 'percentage' => 10]]],
                        'leave_composition' => ['total' => 1, 'items' => [['label' => 'Cuti tahunan', 'count' => 1, 'percentage' => 100]]],
                        'attendance_trend' => [['date' => '2026-12-30', 'is_holiday' => false, 'late' => 1, 'cuti' => 1, 'sakit' => 0, 'izin' => 0, 'alpha' => 0]],
                        'branches' => [['id' => 1, 'name' => 'Kantor Contoh', 'total' => 10, 'present' => 8, 'late' => 1, 'leave' => 1, 'missing' => 1, 'present_percentage' => 80]],
                    ],
                    'meta' => ['timezone' => 'Asia/Jakarta', 'date' => '2026-12-30', 'period' => ['mode' => 'daily', 'from' => '2026-12-24', 'to' => '2026-12-30', 'interval' => 'day']],
                ],
            ],
            'defaultMonth' => $period['period_month'], 'cutoffDay' => $period['cutoff_day'],
            'ability' => self::ABILITY, 'maxRangeDays' => self::MAX_RANGE_DAYS, 'legend' => $legend,
            'canManageTokens' => Access::admin($user),
            'tokens' => Access::admin($user) ? $user->tokens()->where('name', 'like', self::TOKEN_PREFIX.'%')->latest('id')
                ->get(['id', 'name', 'created_at', 'last_used_at', 'expires_at', 'encrypted_token', 'app_code'])
                ->map(fn ($token) => ['app_code' => $token->getAttribute('app_code'), 'id' => $token->id, 'name' => substr($token->name, strlen(self::TOKEN_PREFIX)), 'created_at' => $token->created_at, 'last_used_at' => $token->last_used_at, 'expires_at' => $token->expires_at, 'copy_available' => $token->getAttribute('encrypted_token') !== null && ! $token->expires_at?->isPast(), 'copy_url' => route('api-docs.tokens.copy', $token->id), 'revoke_url' => route('api-docs.tokens.destroy', $token->id)]) : [],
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
        $documentation['dashboardEndpoints'] = [];
        foreach ([
            'attendance-composition' => 'Komposisi kehadiran',
            'leave-composition' => 'Komposisi jenis cuti',
            'attendance-trend' => 'Tren kehadiran',
            'branches' => 'Kehadiran per cabang',
        ] as $section => $name) {
            $key = str_replace('-', '_', $section);
            $entry = [...$documentation['dashboard'], 'id' => $section, 'name' => $name, 'endpoint' => route('api.dashboard.section', ['section' => $section])];
            $entry['sampleResponse']['data'] = [$key => $entry['sampleResponse']['data'][$key]];
            if (in_array($section, ['attendance-composition', 'branches'], true)) {
                unset($entry['parameters']['chart_period']);
            }
            $documentation['dashboardEndpoints'][] = $entry;
        }

        return $documentation;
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
