<?php

namespace App\Services;

use App\Models\EmployeeRequest;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

class AttendanceBreakdown
{
    public const COLORS = ['present' => '#DCFCE7', 'absent' => '#FEE2E2', 'late' => '#FEF3C7', 'other' => '#E2E8F0', 'empty' => '#F3F4F6', 'even' => '#F6F8FB', 'odd' => '#FFFFFF'];

    public static function codeColor(?string $code): string
    {
        $codes = explode('/', $code ?? '');

        return self::COLORS[match (true) {
            in_array('A', $codes, true) => 'absent',
            in_array('LI', $codes, true) => 'late',
            in_array('H', $codes, true) => 'present',
            trim($code ?? '') === '' => 'empty',
            default => 'other',
        }];
    }

    public const IDENTITY = ['nip' => 'NIP', 'name' => 'Pegawai', 'work_unit' => 'Unit kerja', 'office_name' => 'Kantor', 'position' => 'Jabatan', 'job_level' => 'Level', 'employee_status' => 'Status pegawai', 'phone' => 'Nomor telepon', 'email' => 'Email'];

    public const TOTALS = ['work_days' => 'Hari kerja', 'attendance_days' => 'Kehadiran', 'holidays' => 'Hari libur', 'absent' => 'Absent', 'sakit' => 'Sakit', 'cuti' => 'Cuti', 'izin' => 'Izin', 'late_clock_in' => 'Late Clock In', 'early_clock_out' => 'Early Clock Out', 'no_clock_in' => 'No Clock In', 'no_clock_out' => 'No Clock Out'];

    public const CODES = [
        'attendance_days' => 'H', 'absent' => 'A', 'sakit' => 'SDS', 'izin' => 'IZN',
        'late_clock_in' => 'LI', 'early_clock_out' => 'EO', 'no_clock_in' => 'NCI', 'no_clock_out' => 'NCO',
    ];

    public const REQUEST_CODES = [
        'DLK' => 'Dinas Luar Kota', 'SDS' => 'Sakit Dengan Surat', 'IZN' => 'Izin',
        'IPC' => 'Izin Pulang Cepat', 'IPCAB' => 'Izin Pulang Cepat After Break',
        'IDT' => 'Izin Datang Terlambat', 'IDTBB' => 'Izin Datang Terlambat Before Break',
        'CT' => 'Cuti Tahunan', 'CM' => 'Cuti Menikah', 'CKM' => 'Cuti Keluarga Meninggal',
        'CL' => 'Cuti Melahirkan', 'CIM' => 'Cuti Istri Melahirkan/Keguguran',
    ];

    public static function reportingRequest(EmployeeRequest $request, array $types): EmployeeRequest
    {
        $details = $request->details ?? [];
        $type = $types[(int) ($details['leave_type_id'] ?? 0)] ?? null;
        $name = $type?->name ?? $details['leave_type_name'] ?? '';
        if ($request->type === 'cuti' && (self::defaultRequestCode($name) === 'SDS'
            || strtoupper((string) ($details['ruang_hadir_type'] ?? '')) === 'SDS')) {
            $request = clone $request;
            $request->type = 'sakit';
        }

        return $request;
    }

    public static function partialPermission(?EmployeeRequest $request, array $types): ?string
    {
        if ($request === null || ! in_array($request->type, ['cuti', 'izin'], true)) {
            return null;
        }
        $details = $request->details ?? [];
        $name = $types[(int) ($details['leave_type_id'] ?? 0)]->name ?? $details['leave_type_name'] ?? '';
        $code = self::defaultRequestCode($name) ?? strtoupper((string) ($details['ruang_hadir_type'] ?? ''));

        return in_array($code, ['IPC', 'IPCAB', 'IDT', 'IDTBB'], true) ? $code : null;
    }

    public static function requestCode(string $status, ?EmployeeRequest $request, array $types): ?string
    {
        $details = $request?->details ?? [];
        $id = (int) ($details['leave_type_id'] ?? 0);
        $source = strtoupper((string) ($details['ruang_hadir_type'] ?? ''));
        $name = mb_strtolower(trim((string) ($details['leave_type_name'] ?? '')));
        $sourceCode = $source === 'DINAS_LUAR' ? 'DLK' : (isset(self::REQUEST_CODES[$source]) ? $source : null);
        if ($sourceCode === null && $name !== '') {
            $sourceCode = self::defaultRequestCode($name);
        }
        if ($id === 0 && $name !== '') {
            foreach ($types as $type) {
                if (mb_strtolower(trim($type->name)) === $name) {
                    return $type->breakdown_code;
                }
            }
        }
        if ($sourceCode !== null && ($id === 0 || ($id === AnnualLeaveService::ANNUAL_TYPE_ID && $source !== '' && $sourceCode !== 'CT'))) {
            foreach ($types as $type) {
                if (self::defaultRequestCode($type->name) === $sourceCode) {
                    return $type->breakdown_code;
                }
            }

            return $sourceCode;
        }
        if ($id === 0 && $status === 'cuti' && $name === '') {
            $id = AnnualLeaveService::ANNUAL_TYPE_ID;
        }
        if (isset($types[$id])) {
            return $types[$id]->breakdown_code;
        }

        return $sourceCode ?? self::CODES[$status] ?? null;
    }

    public static function defaultRequestCode(string $name): ?string
    {
        $name = mb_strtolower(trim($name));
        $name = str_replace([' (special leave)', ' atau ', '/', ' dokter'], ['', '/', '/', ''], $name);
        $labels = array_map('mb_strtolower', self::REQUEST_CODES);
        $code = array_search($name, $labels, true);

        return $code === false ? null : $code;
    }

    public static function period(array $filters): array
    {
        if (($filters['period_mode'] ?? 'month') === 'range') {
            unset($filters['period_month']);

            return [...$filters, 'cutoff_day' => null];
        }
        $cutoff = (int) app(ApplicationSettings::class)->values()['attendance_cutoff_day'];
        $today = CarbonImmutable::today('Asia/Jakarta');
        $month = isset($filters['period_month'])
            ? CarbonImmutable::parse($filters['period_month'].'-01', 'Asia/Jakarta')
            : $today->startOfMonth()->addMonths($today->day > $cutoff ? 1 : 0);
        $previous = $month->subMonth();

        return [...$filters, 'period_month' => $month->format('Y-m'), 'cutoff_day' => $cutoff,
            'from' => $previous->day(min($cutoff, $previous->daysInMonth))->addDay()->toDateString(),
            'to' => $month->day(min($cutoff, $month->daysInMonth))->toDateString()];
    }

    public static function dates(array $filters): array
    {
        $holidays = DB::table('holidays')->whereBetween('date', [$filters['from'], $filters['to']])->pluck('name', 'date');
        $dates = [];
        foreach (CarbonPeriod::create($filters['from'], $filters['to']) as $day) {
            $date = $day->toDateString();
            $holiday = $holidays[$date] ?? null;
            $dates[$date] = [
                'day' => $day->format('d'), 'month' => $day->locale('id')->translatedFormat('F Y'),
                'highlight' => match (true) {
                    $holiday !== null, $day->isSunday() => '#FCE8EA',
                    $day->isSaturday() => '#E5F0FF',
                    default => null,
                },
                'label' => $holiday ? $date.' · '.$holiday : $date,
            ];
        }

        return $dates;
    }

    public static function legend(): array
    {
        return [
            '-' => 'Tanpa kode kehadiran',
            'H' => 'Hadir', 'A' => 'Absent (tanpa Clock In dan Clock Out)', 'LI' => 'Late In',
            'NCI' => 'No Clock In (hanya Clock Out)', 'NCO' => 'No Clock Out (hanya Clock In)',
            ...self::REQUEST_CODES, 'EO' => 'Early Out',
            ...DB::table('leave_types')->whereNotNull('breakdown_code')->pluck('name', 'breakdown_code')->all(),
        ];
    }
}
