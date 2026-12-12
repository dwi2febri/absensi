<?php

namespace App\Services;

use App\Models\EmployeeRequest;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StorageManager
{
    private function photoQuery(User $user): Builder
    {
        return DB::table('attendance_event_photos as p')
            ->join('attendance_events as e', 'e.id', '=', 'p.attendance_event_id')
            ->join('attendance_sessions as s', 's.id', '=', 'e.attendance_session_id')
            ->join('employees as employee', 'employee.id', '=', 's.employee_id')
            ->when(! Access::global($user), fn (Builder $query) => $query->whereIn('s.employee_snapshot->office_id', Access::officeIds($user)));
    }

    private function recycleQuery(User $user): Builder
    {
        $photos = $this->photoQuery($user)->whereNotNull('p.deleted_at')->selectRaw("p.attendance_event_id as id, 'photo' as kind, employee.name as title, employee.nip as subtitle, p.deleted_at, LENGTH(p.encrypted_photo) as bytes");
        $offices = DB::table('offices')->whereNotNull('deleted_at')
            ->when(! Access::global($user), fn (Builder $query) => $query->whereIn('id', Access::officeIds($user)))
            ->selectRaw("id, 'office' as kind, name as title, code as subtitle, deleted_at, 0 as bytes");
        $shifts = DB::table('shifts')->whereNotNull('deleted_at')
            ->when(! Access::global($user), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->selectRaw("id, 'shift' as kind, name as title, '' as subtitle, deleted_at, 0 as bytes");
        $records = DB::table('recycled_records')->when(! Access::global($user), fn (Builder $query) => $query->whereIn('office_id', Access::officeIds($user)))
            ->selectRaw("id, kind, title, '' as subtitle, deleted_at, LENGTH(payload) as bytes");

        return DB::query()->fromSub($photos->unionAll($offices)->unionAll($shifts)->unionAll($records), 'recycled');
    }

    /** @param array<string, mixed> $filters */
    public function data(User $user, array $filters): array
    {
        Access::manage($user);
        $tab = $filters['storage_tab'] ?? 'documents';
        $isBin = $tab === 'recycle';
        $live = $this->photoQuery($user)->whereNull('p.deleted_at');
        $bin = $this->recycleQuery($user);
        $summary = [
            'photos' => (clone $live)->count(),
            'photo_bytes' => (int) (clone $live)->sum(DB::raw('LENGTH(p.encrypted_photo)')),
            'recycled' => (clone $bin)->count(),
            'recycled_bytes' => (int) (clone $bin)->sum('bytes'),
        ];
        if ($tab === 'requests') {
            return ['rows' => $this->requestDocuments($user, $filters), 'summary' => $summary, 'tab' => $tab];
        }

        if (! $isBin) {
            if (isset($filters['branch_id']) || isset($filters['office_id'])) {
                $live->whereIn('s.employee_snapshot->office_id', app(ReportService::class)->offices($user, $filters));
            }
            if (! empty($filters['storage_action'])) {
                $live->where('e.action', $filters['storage_action']);
            }
        }
        $query = $isBin ? $bin : $live->selectRaw("p.attendance_event_id as id, 'photo' as kind, employee.name as title, employee.nip as subtitle, e.action, e.server_time as captured_at, LENGTH(p.encrypted_photo) as bytes");
        $nameColumn = $isBin ? 'title' : 'employee.name';
        $dateColumn = $isBin ? 'deleted_at' : 's.work_date';
        $rows = $query->when(! empty($filters['q']), fn (Builder $q) => $q->where($nameColumn, 'like', '%'.$filters['q'].'%'))
            ->when(! empty($filters['from']), fn (Builder $q) => $isBin
                ? $q->where($dateColumn, '>=', CarbonImmutable::parse($filters['from'], 'Asia/Jakarta')->startOfDay()->setTimezone(config('app.timezone')))
                : $q->whereDate($dateColumn, '>=', $filters['from']))
            ->when(! empty($filters['to']), fn (Builder $q) => $isBin
                ? $q->where($dateColumn, '<', CarbonImmutable::parse($filters['to'], 'Asia/Jakarta')->addDay()->startOfDay()->setTimezone(config('app.timezone')))
                : $q->whereDate($dateColumn, '<=', $filters['to']))
            ->orderByDesc($isBin ? 'deleted_at' : 'e.server_time')->orderByDesc('id')->paginate(24)->withQueryString();
        $rows->through(function (object $row) use ($isBin): array {
            $dateColumn = $isBin ? 'deleted_at' : 'captured_at';
            $row->{$dateColumn} = CarbonImmutable::parse($row->{$dateColumn}, config('app.timezone'))->toISOString();

            return [...(array) $row, 'key' => $row->kind.':'.$row->id,
                'photo_url' => $row->kind !== 'photo' ? null : ($isBin
                    ? route('storage.photo', ['event' => $row->id])
                    : route('attendance.photo', ['event' => $row->id])),
            ];
        });

        return ['rows' => $rows, 'summary' => $summary, 'tab' => $tab];
    }

    private function requestDocuments(User $user, array $filters): LengthAwarePaginator
    {
        return EmployeeRequest::query()->whereIn('employee_requests.office_id', app(ReportService::class)->offices($user, $filters))
            ->join('employees', 'employees.id', '=', 'employee_requests.employee_id')
            ->join('offices', 'offices.id', '=', 'employee_requests.office_id')
            ->where(fn ($query) => $query->where('employee_requests.attachment_path', '!=', '')
                ->orWhereJsonLength('employee_requests.attachments', '>', 0))
            ->orderByDesc('employee_requests.id')
            ->paginate(24, [
                'employee_requests.id', 'employee_requests.type', 'employee_requests.details', 'employee_requests.created_at',
                'employee_requests.attachment_path', 'employee_requests.attachment_name', 'employee_requests.attachments',
                'employees.name as employee_name', 'employees.nip', 'offices.name as office_name',
            ])->withQueryString()->through(function (EmployeeRequest $request): array {
                $files = [];
                if ($legacy = $request->fileForDownload(null)) {
                    $files[] = ['name' => $legacy['name'] ?: 'Lampiran', 'url' => route('requests.attachment', ['request' => $request->id], absolute: false)];
                }
                foreach ($request->attachment_files as $index => $file) {
                    $files[] = [
                        'name' => $file['name'],
                        'url' => route('requests.attachment', ['request' => $request->id, 'index' => $index], absolute: false),
                    ];
                }

                return [
                    'id' => $request->id, 'employee_name' => $request->employee_name, 'nip' => $request->nip,
                    'office_name' => $request->office_name, 'type' => $request->type,
                    'leave_type_name' => $request->type === 'cuti' ? ($request->details['leave_type_name'] ?? null) : null,
                    'created_at' => $request->created_at?->toISOString(), 'files' => $files,
                ];
            });
    }

    public function archiveAssignment(LocationAssignment $assignment, int $officeId, string $name): void
    {
        DB::table('recycled_records')->insert([
            'kind' => 'assignment', 'source_id' => $assignment->id, 'office_id' => $officeId,
            'title' => 'Penugasan lokasi '.$name, 'payload' => json_encode($assignment->getAttributes(), JSON_THROW_ON_ERROR), 'deleted_at' => now(),
        ]);
    }

    /**
     * @param  list<string>  $keys
     * @return array{processed: int, skipped: list<string>}
     */
    public function mutate(User $user, string $operation, array $keys): array
    {
        Access::manage($user);

        return DB::transaction(function () use ($user, $operation, $keys): array {
            $processed = 0;
            $skipped = [];
            foreach ($keys as $key) {
                [$kind, $id] = explode(':', $key);
                $id = (int) $id;
                if ($kind === 'photo') {
                    $query = $this->photoQuery($user)->where('p.attendance_event_id', $id);
                    $record = $query->lockForUpdate()->first(['p.attendance_event_id', 'p.deleted_at']);
                    abort_unless($record, 404);
                    $target = DB::table('attendance_event_photos')->where('attendance_event_id', $id);
                    if ($operation === 'trash') {
                        abort_if($record->deleted_at !== null, 404);
                        $target->update(['deleted_at' => now()]);
                    } else {
                        abort_if($record->deleted_at === null, 404);
                        $operation === 'restore' ? $target->update(['deleted_at' => null]) : $target->delete();
                    }
                } elseif (in_array($kind, ['office', 'shift'], true)) {
                    abort_if($operation === 'trash', 422);
                    if ($kind === 'office') {
                        Access::office($user, $id);
                    } else {
                        abort_unless(Access::global($user), 403);
                    }
                    $model = ($kind === 'office' ? Office::onlyTrashed() : Shift::onlyTrashed())->lockForUpdate()->findOrFail($id);
                    if ($operation === 'restore') {
                        $model->restore();
                    } else {
                        try {
                            $this->ensureUnreferenced($kind, $id);
                        } catch (ValidationException $exception) {
                            $skipped[] = $model->name.': '.implode(' ', $exception->errors()['items']);

                            continue;
                        }
                        if ($kind === 'office') {
                            DB::table('attendance_locations')->where('office_id', $id)->delete();
                        }
                        $model->forceDelete();
                    }
                } else {
                    abort_if($operation === 'trash', 422);
                    $record = DB::table('recycled_records')->where('id', $id)->where('kind', $kind)->lockForUpdate()->first();
                    abort_unless($record, 404);
                    Access::office($user, $record->office_id);
                    if ($operation === 'restore') {
                        $payload = json_decode($record->payload, true, 512, JSON_THROW_ON_ERROR);
                        if (DB::table('employee_attendance_locations')->where('id', $payload['id'])->exists()
                            || DB::table('employee_attendance_locations')->where('employee_id', $payload['employee_id'])->where('attendance_location_id', $payload['attendance_location_id'])->where('valid_from', $payload['valid_from'])->exists()) {
                            throw ValidationException::withMessages(['items' => 'Penugasan pengganti sudah tersedia. Hapus permanen arsip ini jika tidak diperlukan.']);
                        }
                        Access::office($user, (int) DB::table('employees')->where('id', $payload['employee_id'])->value('office_id'));
                        DB::table('employee_attendance_locations')->insert($payload);
                    }
                    DB::table('recycled_records')->where('id', $id)->delete();
                }
                Access::audit($user, 'storage.'.$operation, $key);
                $processed++;
            }
            if ($processed === 0 && $skipped !== []) {
                throw ValidationException::withMessages(['items' => implode(' ', $skipped)]);
            }

            return ['processed' => $processed, 'skipped' => $skipped];
        });
    }

    private function ensureUnreferenced(string $kind, int $id): void
    {
        $tables = $kind === 'office'
            ? ['employees', 'employee_assignments', 'employee_requests', 'documents', 'announcements', 'user_offices', 'recycled_records']
            : ['work_schedules', 'weekly_schedule_activations'];
        $column = $kind === 'office' ? 'office_id' : 'shift_id';
        foreach ($tables as $table) {
            if (DB::table($table)->where($column, $id)->exists()) {
                throw ValidationException::withMessages(['items' => 'Data masih terhubung dengan penempatan atau riwayat. Pulihkan data ini atau biarkan di recycle bin.']);
            }
        }
        if ($kind === 'office' && DB::table('attendance_sessions')->where('employee_snapshot->office_id', $id)->exists()) {
            throw ValidationException::withMessages(['items' => 'Kantor masih digunakan dalam riwayat absensi dan tidak dapat dihapus permanen.']);
        }
        if ($kind === 'office') {
            $locations = DB::table('attendance_locations')->where('office_id', $id)->lockForUpdate()->pluck('id');
            foreach (['attendance_events', 'employee_attendance_locations'] as $table) {
                if (DB::table($table)->whereIn('attendance_location_id', $locations)->exists()) {
                    throw ValidationException::withMessages(['items' => 'Titik absensi kantor masih digunakan dalam riwayat atau penugasan lokasi.']);
                }
            }
            if (DB::table('recycled_records')->where('kind', 'assignment')->whereIn('payload->attendance_location_id', $locations)->exists()) {
                throw ValidationException::withMessages(['items' => 'Titik absensi kantor masih terhubung dengan penugasan di recycle bin.']);
            }
        }
    }
}
