<?php

namespace App\Http\Controllers;

use App\Http\Requests\AttendanceBreakdownApiRequest;
use App\Services\AttendanceBreakdown;
use App\Services\ReportService;
use App\Services\SemarDataApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;

class AttendanceBreakdownApiController extends Controller
{
    public function index(AttendanceBreakdownApiRequest $request, ReportService $reports, SemarDataApi $api): JsonResponse
    {
        $filters = AttendanceBreakdown::period([...$request->validated(), 'view' => 'breakdown']);
        $dates = array_keys(AttendanceBreakdown::dates($filters));
        $rows = $reports->attendanceRecap($request->user(), $filters);
        $perPage = $request->integer('per_page', 50);
        $page = $request->integer('page', 1);
        $paginator = new LengthAwarePaginator($rows->forPage($page, $perPage)->map(fn (array $row) => $api->row($row, $dates))->values(), $rows->count(), $perPage, $page, [
            'path' => route('api.attendance-breakdown'), 'query' => Arr::except($filters, ['view', 'cutoff_day', 'page']),
        ]);

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'timezone' => 'Asia/Jakarta',
                'period' => ['mode' => $filters['period_mode'] ?? 'month', 'month' => $filters['period_month'] ?? null, 'from' => $filters['from'], 'to' => $filters['to'], 'cutoff_day' => $filters['cutoff_day']],
                'dates' => $dates, 'legend' => AttendanceBreakdown::legend(),
                'pagination' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $perPage, 'total' => $paginator->total()],
            ],
            'links' => ['first' => $paginator->url(1), 'last' => $paginator->url($paginator->lastPage()), 'prev' => $paginator->previousPageUrl(), 'next' => $paginator->nextPageUrl()],
        ])->header('Cache-Control', 'no-store, private');
    }
}
