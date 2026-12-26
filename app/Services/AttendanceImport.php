<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetReadException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use ZipArchive;

class AttendanceImport
{
    public const HEADERS = ['ID pegawai', 'Tanggal absensi', 'Aksi absensi', 'Jam tercatat'];

    private const COLUMNS = ['IN' => 'check_in_at', 'OUT' => 'check_out_at'];

    private const INVALID_TIME_ROWS = 'invalid_time_rows';

    private const EXCEL_MAX_ROWS = 50_000;

    private const EXCEL_BATCH_ROWS = 10_000;

    private const EXCEL_BATCH_CELLS = 40_000;

    /**
     * @param  array<int, string>  $corrections
     * @return array{total: int, filled: int, created: int, current_office: int, presence_only: int, presence_only_rows: int, approved_leave_rows: int, skipped: array<string, int>, order_conflicts: list<array>}
     */
    public function process(User $actor, UploadedFile $file, bool $apply, bool $recordWithoutTimes = false, bool $includeApprovedLeave = false, array $corrections = []): array
    {
        $employees = [];
        $employeeNames = [];
        foreach (Employee::query()->select('id', 'nip', 'simpeg_id', 'name')->cursor() as $employee) {
            if (! $apply) {
                $employeeNames[$employee->id] = ['name' => $employee->name, 'nip' => $employee->nip];
            }
            foreach ([$employee->nip, $employee->simpeg_id, $employee->ssoEmployeeId()] as $identifier) {
                $key = mb_strtolower(trim($identifier));
                if ($key !== '') {
                    $employees[$key] = array_key_exists($key, $employees) && $employees[$key] !== $employee->id
                        ? null : $employee->id;
                }
            }
        }

        $totals = ['total' => 0, 'filled' => 0, 'created' => 0, 'current_office' => 0, 'presence_only' => 0, 'presence_only_rows' => 0, 'approved_leave_rows' => 0, 'skipped' => [], 'order_conflicts' => []];
        $proposals = [];
        $sourceRows = [];
        $matchedEmployees = [];
        $wib = new DateTimeZone('Asia/Jakarta');
        $storageTimezone = new DateTimeZone(config('app.timezone'));
        $now = now()->getTimestamp();
        $today = now($wib)->toDateString();
        foreach ($this->rows($file) as [$identifier, $date, $action, $time]) {
            $totals['total']++;
            $row = $totals['total'];
            $action = strtoupper(str_replace([' ', '-'], '_', trim($action)));
            $column = preg_match('/^(?:CHECK|CLOCK)_(IN|OUT)$/D', $action, $parts) ? self::COLUMNS[$parts[1]] : null;
            $timestamp = $column ? $this->timestamp($date, $corrections[$row] ?? $time, $column, $wib) : null;
            if (isset($corrections[$row])) {
                if (! $timestamp || $timestamp->getTimestamp() > $now) {
                    throw ValidationException::withMessages(['corrections' => 'Jam koreksi tidak valid. Gunakan HH:MM atau YYYY-MM-DD HH:MM dalam WIB.']);
                }
                unset($corrections[$row]);
            }
            $employeeId = $employees[mb_strtolower(trim($identifier))] ?? null;
            if (! $timestamp || $timestamp->getTimestamp() > $now) {
                if ($recordWithoutTimes && $employeeId !== null && $date <= $today && $this->workDay($date, $wib) !== null) {
                    $matchedEmployees[$employeeId] = true;
                    $proposals[$date][$employeeId][self::INVALID_TIME_ROWS] =
                        ($proposals[$date][$employeeId][self::INVALID_TIME_ROWS] ?? 0) + 1;
                } else {
                    $this->skip($totals, 'invalid');
                }

                continue;
            }
            if ($employeeId === null) {
                $this->skip($totals, 'employee');

                continue;
            }

            $value = $timestamp->setTimezone($storageTimezone)->format('Y-m-d H:i:s');
            $matchedEmployees[$employeeId] = true;
            if (array_key_exists($column, $proposals[$date][$employeeId] ?? [])) {
                $previous = $proposals[$date][$employeeId][$column];
                if ($previous === $value) {
                    $this->skip($totals, 'duplicate');
                } else {
                    $proposals[$date][$employeeId][$column] = null;
                    $this->skip($totals, 'conflict', $previous === null ? 1 : 2);
                }

                continue;
            }
            $proposals[$date][$employeeId][$column] = $value;
            if (! $apply) {
                $sourceRows[$date][$employeeId][$column] = $row;
            }
        }
        if ($corrections !== []) {
            throw ValidationException::withMessages(['corrections' => 'Baris koreksi tidak ditemukan dalam file.']);
        }

        ksort($proposals);
        $process = function () use ($actor, $proposals, $sourceRows, $employeeNames, $apply, $totals, $matchedEmployees, $recordWithoutTimes, $includeApprovedLeave): array {
            $result = $totals;
            if ($apply) {
                $ids = array_keys($matchedEmployees);
                sort($ids);
                foreach (array_chunk($ids, 500) as $chunk) {
                    Employee::whereIntegerInRaw('id', $chunk)->orderBy('id')->lockForUpdate()->get(['id']);
                }
            }
            $offices = Office::withTrashed()->whereIntegerInRaw('id', app(ReportService::class)->offices($actor, []))->pluck('name', 'id')->all();
            foreach ($proposals as $date => $byEmployee) {
                foreach (array_chunk($byEmployee, 500, preserve_keys: true) as $batch) {
                    $this->fillSessions($date, $batch, $sourceRows[$date] ?? [], $employeeNames, $offices, $apply, $recordWithoutTimes, $includeApprovedLeave, $result);
                }
            }
            if ($apply && ($result['filled'] > 0 || $result['presence_only'] > 0)) {
                Access::audit($actor, 'attendance.import', 'attendance_sessions', $result);
            }

            return $result;
        };

        return $apply ? DB::transaction($process, 3) : $process();
    }

    private function fillSessions(string $date, array $batch, array $sourceRows, array $employeeNames, array $offices, bool $apply, bool $recordWithoutTimes, bool $includeApprovedLeave, array &$result): void
    {
        $query = AttendanceSession::where('work_date', $date)->whereIntegerInRaw('employee_id', array_keys($batch))->orderBy('id');
        $sessions = ($apply ? $query->lockForUpdate() : $query)
            ->get(['id', 'employee_id', 'employee_snapshot', ...array_values(self::COLUMNS)])->keyBy('employee_id');

        $missing = [];
        foreach ($batch as $employeeId => $proposed) {
            $proposed = array_filter($proposed);
            if ($proposed === []) {
                continue;
            }
            $session = $sessions->get($employeeId);
            if (! $session) {
                $missing[$employeeId] = $proposed;

                continue;
            }
            $rowCount = count($proposed) + (isset($proposed[self::INVALID_TIME_ROWS]) ? $proposed[self::INVALID_TIME_ROWS] - 1 : 0);
            if (! isset($offices[$session->employee_snapshot['office_id'] ?? 0])) {
                $this->skip($result, 'scope', $rowCount);

                continue;
            }
            if ($recordWithoutTimes) {
                $this->skip($result, 'existing_session', $rowCount);

                continue;
            }
            $changes = [];
            foreach ($proposed as $column => $value) {
                if ($session->{$column} !== null) {
                    $this->skip($result, 'filled');
                } else {
                    $changes[$column] = $value;
                }
            }
            if ($changes === []) {
                continue;
            }
            $entry = $changes['check_in_at'] ?? $session->getRawOriginal('check_in_at');
            $exit = $changes['check_out_at'] ?? $session->getRawOriginal('check_out_at');
            if ($entry && $exit && $exit <= $entry) {
                $this->skip($result, 'order', count($changes));
                if (! $apply) {
                    $this->addOrderConflict($result, $date, $employeeNames[$employeeId]['name'], $employeeNames[$employeeId]['nip'], $entry, $exit, array_intersect_key($sourceRows[$employeeId], $changes));
                }

                continue;
            }
            if ($apply) {
                $update = DB::table('attendance_sessions')->where('id', $session->id);
                foreach (array_keys($changes) as $column) {
                    $update->whereNull($column);
                }
                if ($update->update($changes) !== 1) {
                    $this->skip($result, 'filled', count($changes));

                    continue;
                }
            }
            $result['filled'] += count($changes);
        }
        if ($missing !== []) {
            $this->createSessions($date, $missing, $sourceRows, $offices, $apply, $recordWithoutTimes, $includeApprovedLeave, $result);
        }
    }

    private function createSessions(string $date, array $missing, array $sourceRows, array $offices, bool $apply, bool $recordWithoutTimes, bool $includeApprovedLeave, array &$result): void
    {
        $placement = DB::table('employee_assignments')->select('office_id')
            ->whereColumn('employee_id', 'employees.id')->where('valid_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', $date))
            ->orderByDesc('valid_from')->orderByDesc('id')->limit(1);
        $employees = Employee::whereIntegerInRaw('id', array_keys($missing))
            ->select('id', 'name', 'nip', 'office_id', 'position')->selectSub($placement, 'historical_office_id')
            ->get()->keyBy('id');
        $onLeave = EmployeeRequest::whereIntegerInRaw('employee_id', array_keys($missing))
            ->whereIn('type', ['cuti', 'sakit', 'izin'])->where('status', 'approved')
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->pluck('employee_id')->flip();
        $calendar = app(WorkCalendarService::class);
        $schedules = $apply ? iterator_to_array($calendar->ranges($employees, $date, $date)) : [];

        foreach ($missing as $id => $changes) {
            $invalidTimeRows = $changes[self::INVALID_TIME_ROWS] ?? 0;
            unset($changes[self::INVALID_TIME_ROWS]);
            $rowCount = count($changes) + $invalidTimeRows;
            $employee = $employees->get($id);
            $officeId = $employee?->historical_office_id ?? $employee?->office_id;
            if (! isset($offices[$officeId])) {
                $this->skip($result, 'scope', $rowCount);

                continue;
            }
            $hasApprovedLeave = $onLeave->has($id);
            if ($hasApprovedLeave && (! $includeApprovedLeave || $changes === [])) {
                $this->skip($result, 'leave', $rowCount);

                continue;
            }
            $entry = $changes['check_in_at'] ?? null;
            $exit = $changes['check_out_at'] ?? null;
            $presenceOnly = $changes === [] || ($entry && $exit && $exit <= $entry);
            if ($presenceOnly) {
                if (! $recordWithoutTimes) {
                    $this->skip($result, 'order', count($changes));
                    if (! $apply && $entry && $exit) {
                        $this->addOrderConflict($result, $date, $employee->name, $employee->nip, $entry, $exit, array_intersect_key($sourceRows[$id], $changes));
                    }

                    continue;
                }
                $result['presence_only']++;
                $result['presence_only_rows'] += $rowCount;
                $changes = [];
                $entry = $exit = null;
            } elseif ($invalidTimeRows > 0) {
                $this->skip($result, 'covered', $invalidTimeRows);
            }
            if ($apply) {
                $schedule = isset($schedules[$id][0]) ? $calendar->snapshot($schedules[$id][0]) : [];
                [$late, $early] = $schedule === [] ? [0, 0] : AttendanceService::timingMinutes(
                    $schedule,
                    $entry ? CarbonImmutable::parse($entry, config('app.timezone')) : null,
                    $exit ? CarbonImmutable::parse($exit, config('app.timezone')) : null,
                );
                AttendanceSession::create([
                    'employee_id' => $id, 'work_date' => $date, ...$changes,
                    'status' => $late > 0 ? 'terlambat' : 'hadir', 'late_minutes' => $late, 'early_minutes' => $early,
                    'schedule_snapshot' => [...$schedule, 'source' => $presenceOnly ? 'import_presence' : 'import'],
                    'employee_snapshot' => [
                        'office_id' => (int) $officeId, 'office_name' => $offices[$officeId], 'name' => $employee->name, 'nip' => $employee->nip,
                        'office_source' => $employee->historical_office_id === null ? 'current' : 'history',
                    ],
                ]);
            }
            $result['created']++;
            $result['current_office'] += $employee->historical_office_id === null ? 1 : 0;
            $result['filled'] += count($changes);
            if ($hasApprovedLeave) {
                $result['approved_leave_rows'] += count($changes);
            }
        }
    }

    /** @param array<string, int> $rows */
    private function addOrderConflict(array &$result, string $date, string $name, string $nip, string $entry, string $exit, array $rows): void
    {
        if (count($result['order_conflicts']) >= 50) {
            return;
        }

        $result['order_conflicts'][] = [
            'date' => $date,
            'name' => $name,
            'nip' => $nip,
            'entry' => CarbonImmutable::parse($entry, config('app.timezone'))->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'exit' => CarbonImmutable::parse($exit, config('app.timezone'))->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            'entry_row' => $rows['check_in_at'] ?? null,
            'exit_row' => $rows['check_out_at'] ?? null,
        ];
    }

    private function skip(array &$result, string $reason, int $count = 1): void
    {
        $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + $count;
    }

    private function workDay(string $date, DateTimeZone $timezone): ?DateTimeImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            return null;
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);

        return $day && $day->format('Y-m-d') === $date ? $day : null;
    }

    private function timestamp(string $date, string $time, string $column, DateTimeZone $timezone): ?DateTimeImmutable
    {
        $day = $this->workDay($date, $timezone);
        if ($day === null) {
            return null;
        }
        if (preg_match('/^\d{2}:\d{2}(?::\d{2})?$/D', $time)) {
            $time = $date.' '.$time;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/D', $time)) {
            return null;
        }
        $format = strlen($time) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
        $timestamp = DateTimeImmutable::createFromFormat('!'.$format, $time, $timezone);
        if (! $timestamp || $timestamp->format($format) !== $time) {
            return null;
        }

        return $timestamp->format('Y-m-d') === $date
            || ($column === 'check_out_at' && $timestamp->format('Y-m-d') === $day->modify('+1 day')->format('Y-m-d'))
            ? $timestamp
            : null;
    }

    /** @return Generator<int, array{string, string, string, string}> */
    private function rows(UploadedFile $file): Generator
    {
        $excel = strtolower($file->getClientOriginalExtension()) === 'xlsx';
        $source = $excel ? $this->excelRows($file->getPathname()) : $this->csvRows($file->getPathname());
        $headers = array_map(fn ($value) => mb_strtolower(trim((string) $value)), $source->current() ?? []);
        $columns = [];
        foreach (self::HEADERS as $header) {
            $indexes = array_keys($headers, mb_strtolower($header), true);
            if (count($indexes) !== 1) {
                throw ValidationException::withMessages(['file' => 'Header wajib muncul satu kali: '.$header.'.']);
            }
            $columns[] = $indexes[0];
        }

        $rowNumber = 0;
        for ($source->next(); $source->valid(); $source->next()) {
            if (++$rowNumber > 100_000) {
                throw ValidationException::withMessages(['file' => 'CSV maksimal 100.000 baris data.']);
            }
            $raw = $source->current();
            $values = array_map(fn (int $index) => $raw[$index] ?? '', $columns);
            if ($excel) {
                foreach ([1, 3] as $index) {
                    $value = $values[$index];
                    if ((is_float($value) || is_int($value)) && $value >= 0 && $value < 3_000_000) {
                        $format = $index === 1 ? 'Y-m-d' : ($value < 1 ? 'H:i:s' : 'Y-m-d H:i:s');
                        $values[$index] = Date::excelToDateTimeObject($value)->format($format);
                    }
                }
            }
            $values = array_map(fn ($value) => trim((string) $value), $values);
            if ($values !== ['', '', '', '']) {
                yield $values;
            }
        }
    }

    private function csvRows(string $path): Generator
    {
        $stream = fopen($path, 'rb');
        try {
            $start = fread($stream, 3) === "\xEF\xBB\xBF" ? 3 : 0;
            fseek($stream, $start);
            $header = fgetcsv($stream, separator: ';', escape: '');
            $separator = is_array($header) && count($header) > 1 ? ';' : ',';
            fseek($stream, $start);
            while (($row = fgetcsv($stream, separator: $separator, escape: '')) !== false) {
                yield $row;
            }
        } finally {
            fclose($stream);
        }
    }

    public function excelRows(string $path, int $maxColumns = 4): Generator
    {
        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak dapat dibaca.']);
        }
        try {
            $bytes = 0;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $bytes += $archive->statIndex($index)['size'];
                if ($bytes > 32 * 1024 * 1024) {
                    throw ValidationException::withMessages(['file' => 'Isi file Excel terlalu besar. Gunakan CSV untuk data yang lebih banyak.']);
                }
            }
        } finally {
            $archive->close();
        }

        $reader = new Xlsx;
        try {
            $info = $reader->listWorksheetInfo($path)[0] ?? null;
            if (! $info || $info['totalColumns'] > $maxColumns) {
                throw ValidationException::withMessages(['file' => $maxColumns === 4 ? 'Gunakan empat kolom pada template Excel.' : 'Jumlah kolom melebihi batas template Excel.']);
            }
            if ($info['totalRows'] > self::EXCEL_MAX_ROWS + 1) {
                throw ValidationException::withMessages([
                    'file' => 'Excel maksimal '.number_format(self::EXCEL_MAX_ROWS, 0, ',', '.').' baris data. Gunakan CSV untuk file yang lebih panjang.',
                ]);
            }
            $reader->setLoadSheetsOnly($info['worksheetName'])->setReadDataOnly(true)->setReadEmptyCells(false);
            $lastColumn = Coordinate::stringFromColumnIndex(max(1, $info['totalColumns']));
            $lastRow = max(1, $info['totalRows']);
            $batchRows = min(self::EXCEL_BATCH_ROWS, max(1, intdiv(self::EXCEL_BATCH_CELLS, max(1, $info['totalColumns']))));
            for ($first = 1; $first <= $lastRow; $first = $last + 1) {
                $last = min($lastRow, $first + $batchRows - 1);
                $reader->setReadFilter(new class($first, $last) implements IReadFilter
                {
                    public function __construct(private int $first, private int $last) {}

                    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                    {
                        return $row >= $this->first && $row <= $this->last;
                    }
                });
                $book = $reader->load($path);
                try {
                    yield from $book->getActiveSheet()->rangeToArrayYieldRows("A{$first}:{$lastColumn}{$last}", null, false, false);
                } finally {
                    $book->disconnectWorksheets();
                }
            }
        } catch (SpreadsheetReadException) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak dapat dibaca.']);
        }
    }
}
