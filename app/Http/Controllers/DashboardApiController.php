<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardApiRequest;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class DashboardApiController extends Controller
{
    public function index(DashboardApiRequest $request, ReportService $reports): JsonResponse
    {
        $date = $request->input('date', today('Asia/Jakarta')->toDateString());
        $period = $request->input('chart_period', 'daily');
        $filters = [...$request->validated(), 'from' => $date, 'to' => $date, 'chart_period' => $period];
        $dashboard = $reports->dashboard($request->user(), $filters);
        $late = min($dashboard['late'], $dashboard['present']);
        $composition = [
            ['key' => 'on_time', 'label' => 'Hadir tepat waktu', 'count' => $dashboard['present'] - $late],
            ['key' => 'late', 'label' => 'Terlambat', 'count' => $late],
            ['key' => 'leave', 'label' => 'Cuti / sakit / izin', 'count' => $dashboard['leave']],
            ['key' => 'missing', 'label' => 'Belum absen', 'count' => $dashboard['missing']],
        ];
        $total = array_sum(array_column($composition, 'count'));
        $attendance = [
            'total' => $total,
            'present_percentage' => $total ? round($dashboard['present'] / $total * 100, 1) : 0,
            'items' => array_map(fn (array $item): array => [...$item, 'percentage' => $total ? round($item['count'] / $total * 100, 1) : 0], $composition),
        ];
        $leave = $period === 'daily' ? $dashboard['leave_types']
            : $reports->dashboardChart($request->user(), [...$filters, 'chart' => 'leave'])['items'];
        $leaveTotal = array_sum(array_column($leave, 'count'));
        $trend = $period === 'daily' ? $dashboard['trend']
            : $reports->dashboardChart($request->user(), [...$filters, 'chart' => 'trend'])['days'];
        $start = match ($period) {
            'monthly' => CarbonImmutable::parse($date)->startOfMonth()->toDateString(),
            'yearly' => CarbonImmutable::parse($date)->startOfYear()->toDateString(),
            default => CarbonImmutable::parse($date)->subDays(6)->toDateString(),
        };

        return response()->json([
            'data' => [
                'attendance_composition' => $attendance,
                'leave_composition' => ['total' => $leaveTotal, 'items' => array_map(fn (array $item): array => [...$item, 'percentage' => $leaveTotal ? round($item['count'] / $leaveTotal * 100, 1) : 0], $leave)],
                'attendance_trend' => $trend,
                'branches' => $dashboard['branches']->map(fn (array $row): array => [
                    ...$row, 'present_percentage' => $row['total'] ? round($row['present'] / $row['total'] * 100, 1) : 0,
                ])->values(),
            ],
            'meta' => [
                'timezone' => 'Asia/Jakarta', 'date' => $date,
                'period' => ['mode' => $period, 'from' => $start, 'to' => $date, 'interval' => $period === 'yearly' ? 'month' : 'day'],
                'units' => ['attendance_composition' => 'pegawai pada date', 'leave_composition' => 'pengajuan disetujui yang mencakup periode', 'attendance_trend' => $period === 'yearly' ? 'jumlah pegawai-hari per bulan' : 'pegawai per tanggal', 'branches' => 'pegawai pada date'],
            ],
        ])->header('Cache-Control', 'no-store, private');
    }
}
