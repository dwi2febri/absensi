<?php

namespace App\Http\Controllers;

use App\Services\Idempotency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class EmployeeAgendaController extends Controller
{
    public function index(Request $request): array
    {
        $entries = $this->entries($request);
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $month = CarbonImmutable::createFromFormat('!Y-m', $data['month']);

        return ['data' => $entries
            ->whereBetween('agenda_date', [$month->toDateString(), $month->endOfMonth()->toDateString()])
            ->orderBy('agenda_date')->orderBy('start_time')->orderBy('id')
            ->get(['id', 'title', 'agenda_date', 'start_time', 'end_time', 'notes'])];
    }

    public function store(Request $request, Idempotency $idempotency): JsonResponse
    {
        $entries = $this->entries($request);
        $data = $this->details($request);
        $employee = $request->user()->employee;

        $result = $idempotency->run($request, 'calendar.agenda.create', function () use ($entries, $employee, $data): array {
            $id = $entries->insertGetId([
                ...$data,
                'employee_id' => $employee->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['data' => ['id' => $id, ...$data]];
        });

        return response()->json($result, 201);
    }

    public function update(Request $request, int $entry): Response
    {
        $query = $this->entries($request)->where('id', $entry);

        DB::transaction(function () use ($query, $request): void {
            abort_unless($query->lockForUpdate()->first(['id']), 404);
            $query->update([...$this->details($request), 'updated_at' => now()]);
        });

        return response()->noContent();
    }

    public function destroy(Request $request, int $entry): Response
    {
        abort_unless($this->entries($request)->where('id', $entry)->delete(), 404);

        return response()->noContent();
    }

    private function entries(Request $request): Builder
    {
        $employee = $request->user()->employee;
        abort_unless($employee?->active, 403, 'Pegawai aktif diperlukan.');

        return DB::table('employee_agenda_entries')->where('employee_id', $employee->id);
    }

    private function details(Request $request): array
    {
        return [
            'start_time' => null,
            'end_time' => null,
            'notes' => null,
            ...$request->validate([
                'employee_id' => ['missing'],
                'title' => ['required', 'string', 'max:120'],
                'agenda_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
                'start_time' => ['nullable', 'required_with:end_time', 'date_format:H:i'],
                'end_time' => ['nullable', 'required_with:start_time', 'date_format:H:i', 'after:start_time'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]),
        ];
    }
}
