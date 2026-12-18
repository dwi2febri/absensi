<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

class AttendanceBreakdown
{
    public const IDENTITY = ['nip' => 'NIP', 'name' => 'Pegawai', 'work_unit' => 'Unit kerja', 'office_name' => 'Kantor', 'position' => 'Jabatan', 'job_level' => 'Level', 'employee_status' => 'Status pegawai'];

    public const TOTALS = ['work_days' => 'Hari kerja', 'attendance_days' => 'Kehadiran', 'off_attendance' => 'Hadir di luar hari kerja', 'days_off' => 'Hari tanpa jadwal', 'holidays' => 'Hari libur', 'absent' => 'Absent', 'sakit' => 'Sakit', 'cuti' => 'Cuti', 'izin' => 'Izin', 'late_clock_in' => 'Late Clock In', 'early_clock_out' => 'Early Clock Out', 'no_clock_in' => 'No Clock In', 'no_clock_out' => 'No Clock Out'];

    public const CODES = [
        'attendance_days' => 'H', 'absent' => 'A', 'sakit' => 'S', 'cuti' => 'C', 'izin' => 'I',
        'late_clock_in' => 'LCI', 'early_clock_out' => 'ECO', 'no_clock_in' => 'NCI', 'no_clock_out' => 'NCO',
        'off_attendance' => 'HL', 'days_off' => 'L', 'holidays' => 'LIB',
    ];

    public static function period(array $filters): array
    {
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
        $collectiveLeave = json_decode(file_get_contents(database_path('seeders/data/national-collective-leave-verified.json')), true, flags: JSON_THROW_ON_ERROR);
        $dates = [];
        foreach (CarbonPeriod::create($filters['from'], $filters['to']) as $day) {
            $date = $day->toDateString();
            $holiday = $holidays[$date] ?? (in_array($date, $collectiveLeave[$day->year]['dates'] ?? [], true) ? 'Cuti bersama nasional' : null);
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
        return array_combine(array_values(self::CODES), array_map(fn (string $metric): string => self::TOTALS[$metric], array_keys(self::CODES)));
    }
}
