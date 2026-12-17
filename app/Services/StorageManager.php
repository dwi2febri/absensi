<?php

namespace App\Services;

use App\Models\EmployeeRequest;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
            ->selectRaw("id, kind, title, '' as subtitle, deleted_at, CASE WHEN kind = 'request_attachment' THEN COALESCE(JSON_EXTRACT(payload, '$.file.size'), 0) + 0 ELSE LENGTH(payload) END as bytes");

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
        $days = 30;
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $periodStart = $today->subDays($days - 1)->setTimezone(config('app.timezone'))->toDateTimeString();
        $periodEnd = $today->addDay()->setTimezone(config('app.timezone'))->toDateTimeString();
        $photoTotals = (clone $live)->selectRaw('COUNT(*) as photos, SUM(LENGTH(p.encrypted_photo)) as bytes')
            ->selectRaw('SUM(CASE WHEN e.server_time >= ? AND e.server_time < ? THEN LENGTH(p.encrypted_photo) ELSE 0 END) as period_bytes', [$periodStart, $periodEnd])
            ->first();
        $summary = [
            'photos' => (int) $photoTotals->photos,
            'photo_bytes' => (int) $photoTotals->bytes,
            'photo_daily_bytes' => (int) round((int) $photoTotals->period_bytes / $days),
            'recycled' => (clone $bin)->count(),
            'recycled_bytes' => (int) (clone $bin)->sum('bytes'),
            'daily_average_days' => $days,
            ...$this->requestDocumentSummary($user, $periodStart, $periodEnd, $days),
            ...$this->registrationDocumentSummary($user, $periodStart, $periodEnd, $days),
        ];
        if ($tab === 'requests') {
            return ['rows' => $this->requestDocuments($user, $filters), 'summary' => $summary, 'tab' => $tab];
        }
        if ($tab === 'registrations') {
            return ['rows' => $this->registrationDocuments($user, $filters), 'summary' => $summary, 'tab' => $tab];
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
                'attachment_url' => $row->kind === 'request_attachment' ? route('storage.request-attachment', ['id' => $row->id], absolute: false) : null,
                'photo_url' => $row->kind !== 'photo' ? null : ($isBin
                    ? route('storage.photo', ['event' => $row->id])
                    : route('attendance.photo', ['event' => $row->id])),
            ];
        });

        return ['rows' => $rows, 'summary' => $summary, 'tab' => $tab];
    }

    private function registrationDocumentQuery(User $user, array $filters): Builder
    {
        return DB::table('face_registration_photos as photo')
            ->join('employees as employee', 'employee.id', '=', 'photo.employee_id')
            ->whereIn('employee.office_id', app(ReportService::class)->offices($user, $filters));
    }

    /** @return array{registration_photos: int, registration_photo_bytes: int, registration_photo_daily_bytes: int} */
    private function registrationDocumentSummary(User $user, string $periodStart, string $periodEnd, int $days): array
    {
        $disk = Storage::disk('local');
        $count = 0;
        $totalBytes = 0;
        $periodBytes = 0;
        foreach ($this->registrationDocumentQuery($user, [])->select('photo.encrypted_path', 'photo.consent_accepted_at')->cursor() as $photo) {
            $bytes = @filesize($disk->path($photo->encrypted_path));
            if ($bytes !== false) {
                $count++;
                $totalBytes += $bytes;
                if ($photo->consent_accepted_at >= $periodStart && $photo->consent_accepted_at < $periodEnd) {
                    $periodBytes += $bytes;
                }
            }
        }

        return [
            'registration_photos' => $count,
            'registration_photo_bytes' => $totalBytes,
            'registration_photo_daily_bytes' => (int) round($periodBytes / $days),
        ];
    }

    private function registrationDocuments(User $user, array $filters): LengthAwarePaginator
    {
        $disk = Storage::disk('local');

        return $this->registrationDocumentQuery($user, $filters)
            ->leftJoin('offices as office', 'office.id', '=', 'employee.office_id')
            ->when(! empty($filters['q']), function (Builder $query) use ($filters): void {
                $term = '%'.$filters['q'].'%';
                $query->where(fn (Builder $search) => $search->whereLike('employee.name', $term)->orWhereLike('employee.nip', $term));
            })
            ->when(! empty($filters['from']), fn (Builder $query) => $query->where('photo.consent_accepted_at', '>=', CarbonImmutable::parse($filters['from'], 'Asia/Jakarta')->startOfDay()->setTimezone(config('app.timezone'))))
            ->when(! empty($filters['to']), fn (Builder $query) => $query->where('photo.consent_accepted_at', '<', CarbonImmutable::parse($filters['to'], 'Asia/Jakarta')->addDay()->startOfDay()->setTimezone(config('app.timezone'))))
            ->orderByDesc('photo.consent_accepted_at')->orderByDesc('photo.id')
            ->paginate(24, ['photo.employee_id', 'photo.encrypted_path', 'photo.consent_accepted_at', 'photo.platform', 'employee.name', 'employee.nip', 'office.name as office_name'])
            ->withQueryString()->through(function (object $row) use ($disk): array {
                $bytes = @filesize($disk->path($row->encrypted_path));

                return [
                    'key' => 'registration:'.$row->employee_id,
                    'id' => $row->employee_id,
                    'kind' => 'registration',
                    'title' => $row->name,
                    'subtitle' => $row->nip,
                    'office_name' => $row->office_name,
                    'platform' => $row->platform,
                    'captured_at' => CarbonImmutable::parse($row->consent_accepted_at, config('app.timezone'))->toISOString(),
                    'bytes' => $bytes === false ? 0 : $bytes,
                    'photo_url' => $bytes !== false ? route('employees.face-photo', ['employee' => $row->employee_id], absolute: false) : null,
                    'reset_url' => route('employees.face.reset', ['employee' => $row->employee_id], absolute: false),
                ];
            });
    }

    /** @return EloquentBuilder<EmployeeRequest> */
    private function requestDocumentQuery(User $user, array $filters): EloquentBuilder
    {
        return EmployeeRequest::query()->whereIn('employee_requests.office_id', app(ReportService::class)->offices($user, $filters))
            ->where(fn (EloquentBuilder $query) => $query->where('employee_requests.attachment_path', '!=', '')
                ->orWhereJsonLength('employee_requests.attachments', '>', 0));
    }

    /** @return array{request_files: int, request_file_bytes: int, request_file_daily_bytes: int} */
    private function requestDocumentSummary(User $user, string $periodStart, string $periodEnd, int $days): array
    {
        $count = 0;
        $bytes = 0;
        $periodBytes = 0;
        $requests = $this->requestDocumentQuery($user, [])
            ->select(['id', 'attachment_path', 'attachment_name', 'attachment_size', 'attachment_mime', 'attachments', 'created_at'])
            ->lazyById();

        foreach ($requests as $request) {
            $createdAt = $request->getRawOriginal('created_at');
            $inPeriod = $createdAt >= $periodStart && $createdAt < $periodEnd;
            foreach ($this->requestFiles($request) as $file) {
                $count++;
                $fileBytes = $this->requestFileSize($file);
                $bytes += $fileBytes;
                if ($inPeriod) {
                    $periodBytes += $fileBytes;
                }
            }
        }

        return [
            'request_files' => $count,
            'request_file_bytes' => $bytes,
            'request_file_daily_bytes' => (int) round($periodBytes / $days),
        ];
    }

    private function requestDocuments(User $user, array $filters): LengthAwarePaginator
    {
        return $this->requestDocumentQuery($user, $filters)
            ->join('employees', 'employees.id', '=', 'employee_requests.employee_id')
            ->join('offices', 'offices.id', '=', 'employee_requests.office_id')
            ->orderByDesc('employee_requests.id')
            ->paginate(20, [
                'employee_requests.id', 'employee_requests.type', 'employee_requests.details', 'employee_requests.created_at',
                'employee_requests.attachment_path', 'employee_requests.attachment_name', 'employee_requests.attachment_size', 'employee_requests.attachment_mime', 'employee_requests.attachments',
                'employees.name as employee_name', 'employees.nip', 'offices.name as office_name',
            ])->withQueryString()->through(function (EmployeeRequest $request): array {
                $files = [];
                foreach ($this->requestFiles($request) as $index => $file) {
                    $fingerprint = hash('sha256', $file['path']);
                    $files[] = [
                        'key' => 'request-file:'.$request->id.':'.$fingerprint,
                        'name' => $file['name'] ?: 'Lampiran',
                        'bytes' => $this->requestFileSize($file),
                        'url' => route('requests.attachment', ['request' => $request->id, 'index' => $index === 'legacy' ? null : $index, 'file' => $fingerprint], absolute: false),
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

    private function requestFileSize(array $file): int
    {
        if (isset($file['size'])) {
            return (int) $file['size'];
        }

        $disk = Storage::disk('local');

        return $disk->exists($file['path']) ? $disk->size($file['path']) : 0;
    }

    private function requestFiles(EmployeeRequest $request): array
    {
        $legacy = $request->fileForDownload(null);

        $files = $legacy ? ['legacy' => [...$legacy, 'size' => $request->attachment_size, 'mime' => $request->attachment_mime]] : [];
        foreach (array_keys($request->attachments ?? []) as $index) {
            $files[$index] = $request->fileForDownload($index);
        }

        return $files;
    }

    public function findRequestFile(EmployeeRequest $request, string $fingerprint): ?array
    {
        return array_find($this->requestFiles($request), fn (array $file): bool => hash_equals(hash('sha256', $file['path']), $fingerprint));
    }

    private function trashRequestFile(User $user, int $id, string $fingerprint): void
    {
        $request = EmployeeRequest::query()->lockForUpdate()->findOrFail($id);
        Access::office($user, $request->office_id);
        foreach ($this->requestFiles($request) as $index => $file) {
            if (! hash_equals(hash('sha256', $file['path']), $fingerprint)) {
                continue;
            }
            $file['name'] = $file['name'] ?: 'Lampiran';
            $file['size'] = $this->requestFileSize($file);
            DB::table('recycled_records')->insert([
                'kind' => 'request_attachment', 'source_id' => $request->id, 'office_id' => $request->office_id,
                'title' => $file['name'], 'payload' => json_encode(['legacy' => $index === 'legacy', 'file' => $file], JSON_THROW_ON_ERROR), 'deleted_at' => now(),
            ]);
            if ($index === 'legacy') {
                $request->update(['attachment_path' => null, 'attachment_name' => null, 'attachment_size' => null, 'attachment_mime' => null]);
            } else {
                $attachments = $request->attachments;
                unset($attachments[$index]);
                $request->update(['attachments' => array_values($attachments)]);
            }

            return;
        }
        abort(404);
    }

    private function restoreRequestFile(User $user, object $record): void
    {
        $request = EmployeeRequest::query()->lockForUpdate()->findOrFail($record->source_id);
        Access::office($user, $request->office_id);
        $payload = json_decode($record->payload, true, 512, JSON_THROW_ON_ERROR);
        $file = $payload['file'];
        if ($payload['legacy'] && ! $request->attachment_path) {
            $request->update(['attachment_path' => $file['path'], 'attachment_name' => $file['name'], 'attachment_size' => $file['size'], 'attachment_mime' => $file['mime']]);
        } else {
            $request->update(['attachments' => [...($request->attachments ?? []), $file]]);
        }
    }

    public function recycledRequestFile(User $user, int $id): array
    {
        Access::manage($user);
        $record = DB::table('recycled_records')->where('kind', 'request_attachment')->find($id);
        abort_unless($record, 404);
        Access::office($user, $record->office_id);

        return json_decode($record->payload, true, 512, JSON_THROW_ON_ERROR)['file'];
    }

    public function requestThumbnail(Request $request, string $file): Response
    {
        $path = Storage::disk('local')->path($file);
        abort_unless(is_file($path), 404);
        $size = filesize($path);
        abort_if($size === false || $size > 10 * 1024 * 1024, 415);
        $dimensions = @getimagesize($path);
        abort_unless($dimensions && $dimensions[0] * $dimensions[1] <= 16000000
            && in_array($dimensions[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true), 415);

        $response = response('', 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ])->setEtag(hash('sha256', 'thumb-jpeg-480-v1|'.$file.'|'.$size.'|'.filemtime($path)));
        if ($response->isNotModified($request)) {
            return $response;
        }

        $bytes = file_get_contents($path);
        $image = $bytes === false ? false : @imagecreatefromstring($bytes);
        abort_if($image === false, 415);

        [$width, $height] = $dimensions;
        $scale = min(1, 480 / max($width, $height));
        $thumbnail = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagefill($thumbnail, 0, 0, imagecolorallocate($thumbnail, 255, 255, 255));
        imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, imagesx($thumbnail), imagesy($thumbnail), $width, $height);
        $thumbnail = PhotoOrientation::apply($thumbnail, $bytes);

        ob_start();
        try {
            $encoded = imagejpeg($thumbnail, null, 70);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        abort_unless($encoded && $jpeg, 500);

        return $response->setContent($jpeg);
    }

    public function requestFileResponse(array $file, bool $preview): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file['path']), 404);
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($preview) {
            $mime = $disk->mimeType($file['path']);
            abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], true), 415, 'Preview tersedia untuk gambar dan PDF.');

            return $disk->response($file['path'], $file['name'], [...$headers, 'Content-Type' => $mime], 'inline');
        }

        return $disk->download($file['path'], $file['name'], $headers);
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
            $filesToPurge = [];
            foreach ($keys as $key) {
                [$kind, $id, $fingerprint] = array_pad(explode(':', $key, 3), 3, null);
                $id = (int) $id;
                if ($kind === 'request-file') {
                    abort_unless($operation === 'trash' && $fingerprint, 422);
                    $this->trashRequestFile($user, $id, $fingerprint);
                } elseif ($kind === 'photo') {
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
                    if ($kind === 'request_attachment') {
                        if ($operation === 'purge') {
                            $filesToPurge[$key] = $record;

                            continue;
                        }
                        $this->restoreRequestFile($user, $record);
                    } elseif ($operation === 'restore') {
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
            foreach ($filesToPurge as $key => $record) {
                $path = json_decode($record->payload, true, 512, JSON_THROW_ON_ERROR)['file']['path'];
                $disk = Storage::disk('local');
                if (! $disk->delete($path) && $disk->exists($path)) {
                    $skipped[] = $record->title.' gagal dihapus dari penyimpanan.';

                    continue;
                }
                DB::table('recycled_records')->where('id', $record->id)->delete();
                Access::audit($user, 'storage.purge', $key);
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
