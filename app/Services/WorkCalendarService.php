<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkCalendarService
{
    public const ALL_WEEKDAYS = [1, 2, 3, 4, 5, 6, 7];

    public function snapshot(array $schedule): array
    {
        $date = $schedule['work_date'];
        $start = CarbonImmutable::parse($date.' '.$schedule['start_time'], 'Asia/Jakarta');
        $end = CarbonImmutable::parse($date.' '.$schedule['end_time'], 'Asia/Jakarta');
        if ($end <= $start) {
            $end = $end->addDay();
        }

        return [
            'shift_id' => $schedule['shift_id'], 'name' => $schedule['name'], 'work_date' => $date,
            'start' => $start->utc()->toIso8601String(), 'end' => $end->utc()->toIso8601String(),
            'grace_minutes' => $schedule['grace_minutes'],
            ...(! empty($schedule['flexible']) ? ['flexible' => true] : []),
            ...(array_key_exists('overnight_checkout', $schedule) ? ['overnight_checkout' => $schedule['overnight_checkout']] : []),
        ];
    }

    public function activate(User $actor, Shift $shift): void
    {
        Access::manage($actor);
        abort_unless(Access::global($actor), 403, 'Pengaktifan untuk semua pegawai memerlukan akses seluruh kantor.');
        DB::transaction(function () use ($actor, $shift) {
            DB::table('shifts')->orderBy('id')->lockForUpdate()->get();
            $shift->refresh();
            abort_if($shift->trashed(), 404);
            abort_if($shift->assignment_only, 422, 'Jadwal khusus hanya berlaku untuk pegawai yang ditugaskan.');
            DB::table('weekly_schedule_activations')->updateOrInsert(
                ['effective_from' => today('Asia/Jakarta')->toDateString()],
                ['shift_id' => $shift->id, 'shift_snapshot' => json_encode($shift->only(['name', 'start_time', 'end_time', 'grace_minutes', 'daily_times'])),
                    'weekdays' => json_encode($shift->weekdays ?? [1, 2, 3, 4, 5]), 'activated_by' => $actor->id,
                    'created_at' => now(), 'updated_at' => now()]
            );
            Access::audit($actor, 'schedule.activate_all', (string) $shift->id, ['weekdays' => $shift->weekdays ?? [1, 2, 3, 4, 5]]);
        });
    }

    public function range(Employee $employee, string $from, string $to, bool $includeFlexible = true): array
    {
        return $this->ranges(collect([$employee]), $from, $to, $includeFlexible)->current();
    }

    /** @param Collection<int, Employee> $employees */
    public function ranges(Collection $employees, string $from, string $to, bool $includeFlexible = true, bool $useCurrentWeeklyFallback = false): \Generator
    {
        if ($employees->isEmpty()) {
            return;
        }

        $ids = $employees->pluck('id')->all();
        $manual = DB::table('work_schedules')->join('shifts', 'shifts.id', '=', 'work_schedules.shift_id')
            ->whereIntegerInRaw('employee_id', $ids)->whereBetween('work_date', [$from, $to])
            ->get(['employee_id', 'work_schedules.id', 'work_date', 'shift_id', 'shifts.name', 'start_time', 'end_time', 'grace_minutes', 'daily_times'])
            ->groupBy('employee_id');
        $weeklyDates = iterator_to_array($this->workingDates($from, $to, $useCurrentWeeklyFallback));
        $custom = $this->customSchedulesBetween($from, $to)->whereIntegerInRaw('employee_custom_schedules.employee_id', $ids)
            ->orderByDesc('employee_custom_schedules.id')
            ->get(['employee_custom_schedules.employee_id', 'shift_id', 'starts_on', 'ends_on', 'stopped_on', 'shifts.name', 'shifts.assignment_only', 'start_time', 'end_time', 'grace_minutes', 'daily_times'])
            ->map(function (object $rule): array {
                $rule->daily_times = json_decode($rule->daily_times, true, flags: JSON_THROW_ON_ERROR);

                return (array) $rule;
            })->groupBy('employee_id');
        $flexiblePositions = $includeFlexible ? $this->flexibleRulesByDate($from, $to) : [];
        if (! $includeFlexible) {
            foreach (CarbonPeriod::create($from, $to) as $day) {
                $flexiblePositions[$day->toDateString()] = [];
            }
        }
        $weekdays = array_map(fn (string $date) => CarbonImmutable::parse($date)->isoWeekday(), array_keys($flexiblePositions));
        $weekdays = array_combine(array_keys($flexiblePositions), $weekdays);
        foreach ($employees as $employee) {
            yield $employee->id => $this->resolveRange($employee, ($manual[$employee->id] ?? collect())->keyBy('work_date'), $custom[$employee->id] ?? collect(), $weeklyDates, $flexiblePositions, $weekdays);
        }
    }

    private function resolveRange(Employee $employee, Collection $manual, Collection $custom, array $weeklyDates, array $flexiblePositions, array $weekdays): array
    {
        $result = [];
        $position = mb_strtolower(trim($employee->position ?? ''));
        foreach ($flexiblePositions as $date => $positions) {
            $weekday = $weekdays[$date];
            $isHoliday = ! array_key_exists($date, $weeklyDates);
            $canWorkOnHoliday = $position === AttendanceService::OVERNIGHT_POSITION || in_array($weekday, $positions[$position]['weekdays'] ?? [], true);
            $override = $custom->first(fn (array $rule) => (! $isHoliday || ($rule['assignment_only'] && ($canWorkOnHoliday || ! empty($rule['daily_times'][$weekday]['flexible']))))
                && $rule['starts_on'] <= $date
                && ($rule['ends_on'] === null || $rule['ends_on'] >= $date)
                && ($rule['stopped_on'] === null || $rule['stopped_on'] > $date) && isset($rule['daily_times'][$weekday]));
            if ($override !== null) {
                unset($override['employee_id'], $override['starts_on'], $override['ends_on'], $override['stopped_on'], $override['assignment_only']);
                $result[] = $this->forDay([...$override, 'id' => null, 'work_date' => $date], $weekday);
            } elseif (isset($positions[$position])) {
                if (! in_array($weekday, $positions[$position]['weekdays'], true)) {
                    continue;
                }
                $result[] = [
                    'id' => null, 'shift_id' => null, 'work_date' => $date, 'name' => 'Absen 24 jam',
                    'start_time' => '00:00:00', 'end_time' => '23:59:59', 'grace_minutes' => 0, 'flexible' => true,
                    ...($position === AttendanceService::OVERNIGHT_POSITION ? ['overnight_checkout' => $positions[$position]['overnight_checkout']] : []),
                ];
            } elseif ($isHoliday) {
                continue;
            } elseif (isset($manual[$date])) {
                $schedule = (array) $manual[$date];
                unset($schedule['employee_id']);
                $schedule['daily_times'] = json_decode($schedule['daily_times'] ?? 'null', true);
                $result[] = $this->forDay($schedule, $weekday);
            } elseif ($weeklyDates[$date] !== null) {
                $result[] = $weeklyDates[$date];
            }
        }

        return $result;
    }

    public function customSchedulesBetween(string $from, string $to): Builder
    {
        return DB::table('employee_custom_schedules')->join('shifts', 'shifts.id', '=', 'employee_custom_schedules.shift_id')
            ->where('starts_on', '<=', $to)
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $from))
            ->where(fn (Builder $query) => $query->whereNull('stopped_on')->orWhere('stopped_on', '>', $from));
    }

    public function customSchedulesOn(string $date, string $employeeColumn): Builder
    {
        return $this->customSchedulesBetween($date, $date)
            ->whereColumn('employee_custom_schedules.employee_id', $employeeColumn)
            ->whereJsonContains('shifts.weekdays', CarbonImmutable::parse($date)->isoWeekday());
    }

    /** @return array<string, array<string, array{weekdays: list<int>, overnight_checkout: bool}>> */
    public function flexibleRulesByDate(string $from, string $to): array
    {
        $positions = DB::table('flexible_attendance_rules')->where('effective_from', '<', $from)
            ->orderByDesc('effective_from')->value('positions');
        $changes = DB::table('flexible_attendance_rules')->whereBetween('effective_from', [$from, $to])
            ->pluck('positions', 'effective_from');
        $byDate = [];
        $selected = $this->decodeFlexibleRules($positions ?? '[]');
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();
            if (isset($changes[$date])) {
                $selected = $this->decodeFlexibleRules($changes[$date]);
            }
            $byDate[$date] = $selected;
        }

        return $byDate;
    }

    /** @return array<string, array{weekdays: list<int>, overnight_checkout: bool}> */
    private function decodeFlexibleRules(string $stored): array
    {
        $rules = [];
        foreach (json_decode($stored, true, flags: JSON_THROW_ON_ERROR) as $position => $rule) {
            if (is_string($rule)) {
                $position = $rule;
                $rule = self::ALL_WEEKDAYS;
            }
            $rules[$position] = [
                'weekdays' => $rule['weekdays'] ?? $rule,
                'overnight_checkout' => $position === AttendanceService::OVERNIGHT_POSITION && ($rule['overnight_checkout'] ?? true),
            ];
        }

        return $rules;
    }

    public function flexiblePositionSettings(): array
    {
        $today = today('Asia/Jakarta')->toDateString();
        $rules = $this->flexibleRulesByDate($today, $today)[$today];
        $selected = array_map('strval', array_keys($rules));
        $options = $this->positionLabels();
        foreach ($selected as $position) {
            if (! $options->has($position)) {
                $options[$position] = $position;
            }
        }

        return [
            'selected' => $selected,
            'rules' => array_map(fn (string $position) => [
                'position' => $position, 'weekdays' => $rules[$position]['weekdays'],
                ...($position === AttendanceService::OVERNIGHT_POSITION ? ['overnight_checkout' => $rules[$position]['overnight_checkout']] : []),
            ], $selected),
            'options' => $options->map(fn (string $label, string $value) => compact('label', 'value'))->values()->all(),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    public function assignmentPositionOptions(User $actor): array
    {
        return $this->positionLabels($actor)
            ->map(fn (string $label, string $value) => compact('label', 'value'))->values()->all();
    }

    /** @return Collection<string, string> */
    private function positionLabels(?User $actor = null): Collection
    {
        $employees = Employee::where('active', true)->whereNotNull('position');
        if ($actor) {
            Access::scope($employees, $actor);
        }

        return $employees->distinct()->orderBy('position')->pluck('position')
            ->mapWithKeys(fn (string $title) => [mb_strtolower(trim($title)) => trim($title)])->except(['']);
    }

    public function assignSpecialSchedule(User $actor, array $data): void
    {
        DB::transaction(function () use ($actor, $data): void {
            $shift = Shift::where('assignment_only', false)->whereKey($data['shift_id'])->lockForUpdate()->firstOrFail();
            $employees = Access::scope(Employee::query(), $actor);
            if ($data['assignment_target'] === 'positions') {
                $selected = $employees->where('active', true)->whereNotNull('position')->get(['id', 'position'])->toBase()
                    ->groupBy(fn (Employee $employee) => mb_strtolower(trim($employee->position)))
                    ->only($data['positions']);
                if ($selected->count() !== count($data['positions'])) {
                    throw ValidationException::withMessages(['positions' => 'Setiap jabatan harus memiliki pegawai aktif dalam cakupan kantor Anda.']);
                }
                $employeeIds = $selected->collapse()->pluck('id')->sort()->values();
            } else {
                $employeeIds = $employees->whereKey($data['employee_ids'])->orderBy('id')->pluck('id');
                abort_unless($employeeIds->count() === count($data['employee_ids']), 403, 'Kantor di luar cakupan akses.');
            }

            $holidays = DB::table('holidays')->whereBetween('date', [$data['from'], $data['to']])->pluck('date')->flip();
            $batches = $employeeIds->chunk(200);
            foreach (CarbonPeriod::create($data['from'], $data['to']) as $day) {
                $date = $day->toDateString();
                if ($holidays->has($date) || ($data['weekdays_only'] && $day->isWeekend())) {
                    continue;
                }
                foreach ($batches as $batch) {
                    WorkSchedule::upsert($batch->map(fn (int $id) => [
                        'employee_id' => $id, 'work_date' => $date, 'shift_id' => $shift->id,
                    ])->values()->all(), ['employee_id', 'work_date'], ['shift_id']);
                }
            }
            Access::audit($actor, 'schedule.assign', 'bulk', [...$data, 'shift_id' => $shift->id, 'employee_ids' => $employeeIds->all()]);
        }, 3);
    }

    public function assignCustomSchedule(User $actor, array $data, array $times): void
    {
        DB::transaction(function () use ($actor, $data, $times): void {
            $employees = Access::scope(Employee::query(), $actor)->whereKey($data['employee_ids'])
                ->where('active', true)->orderBy('id')->lockForUpdate()->get(['id']);
            abort_unless($employees->count() === count($data['employee_ids']), 403, 'Pegawai tidak aktif atau di luar cakupan kantor.');
            $from = $data['from'];
            $to = $data['to'] ?? null;
            $overlaps = $this->customSchedulesBetween($from, $to ?? '9999-12-31')
                ->whereIn('employee_custom_schedules.employee_id', $employees->modelKeys())
                ->where(fn (Builder $query) => $query->whereNull('stopped_on')->orWhereColumn('stopped_on', '>', 'starts_on'));
            if ($overlaps->exists()) {
                throw ValidationException::withMessages(['employee_ids' => 'Ada pegawai dengan penugasan khusus yang bertumpang tindih. Hentikan penugasan sebelumnya atau pilih rentang lain.']);
            }
            $shift = Shift::create([
                ...array_intersect_key(reset($times), array_flip(['start_time', 'end_time', 'grace_minutes'])), 'name' => $data['name'], 'weekdays' => array_keys($times),
                'daily_times' => $times, 'assignment_only' => true,
            ]);
            $now = now();
            foreach ($employees->chunk(100) as $batch) {
                DB::table('employee_custom_schedules')->insert($batch->map(fn (Employee $employee) => [
                    'employee_id' => $employee->id, 'shift_id' => $shift->id, 'starts_on' => $from, 'ends_on' => $to,
                    'created_at' => $now, 'updated_at' => $now,
                ])->values()->all());
            }
            Access::audit($actor, 'schedule.custom.assign', (string) $shift->id, $data);
        }, 3);
    }

    public function stopCustomSchedule(User $actor, int $id): void
    {
        DB::transaction(function () use ($actor, $id): void {
            $rule = DB::table('employee_custom_schedules')->find($id);
            abort_unless($rule, 404);
            Access::scope(Employee::query(), $actor)->lockForUpdate()->findOrFail($rule->employee_id);
            $today = today('Asia/Jakarta')->toDateString();
            $stopped = DB::table('employee_custom_schedules')->where('id', $id)->whereNull('stopped_on')
                ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
                ->update(['stopped_on' => $today, 'updated_at' => now()]);
            if ($stopped) {
                Access::audit($actor, 'schedule.custom.stop', (string) $id, ['employee_id' => $rule->employee_id, 'stopped_on' => $today]);
            }
        }, 3);
    }

    /** @param list<array{position: string, weekdays: list<int|string>, overnight_checkout?: bool}> $rules */
    public function saveFlexiblePositions(User $actor, array $rules): void
    {
        $date = today('Asia/Jakarta')->toDateString();
        $weekdays = [];
        foreach ($rules as $rule) {
            $days = array_unique(array_map('intval', $rule['weekdays']));
            sort($days);
            $weekdays[$rule['position']] = $rule['position'] === AttendanceService::OVERNIGHT_POSITION && ! ($rule['overnight_checkout'] ?? true)
                ? ['weekdays' => $days, 'overnight_checkout' => false]
                : $days;
        }
        ksort($weekdays);
        DB::transaction(function () use ($actor, $date, $weekdays): void {
            DB::table('flexible_attendance_rules')->upsert([
                ['effective_from' => $date, 'positions' => json_encode((object) $weekdays, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()],
            ], ['effective_from'], ['positions', 'updated_at']);
            Access::audit($actor, 'schedule.flexible_positions', $date, ['positions' => array_keys($weekdays), 'weekdays' => $weekdays]);
        });
    }

    /** @return iterable<string, array|null> */
    public function workingDates(string $from, string $to, bool $useCurrentWeeklyFallback = false): iterable
    {
        $prior = DB::table('weekly_schedule_activations')->where('effective_from', '<=', $from)->orderByDesc('effective_from')->first();
        if ($prior === null && $useCurrentWeeklyFallback) {
            $prior = DB::table('weekly_schedule_activations')->where('effective_from', '<=', today('Asia/Jakarta')->toDateString())
                ->orderByDesc('effective_from')->first();
        }
        $rules = DB::table('weekly_schedule_activations')->whereBetween('effective_from', [$from, $to])->orderBy('effective_from')->get()->keyBy('effective_from');
        $holidays = DB::table('holidays')->whereBetween('date', [$from, $to])->pluck('date')->flip();
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();
            $prior = $rules[$date] ?? $prior;
            if ($holidays->has($date)) {
                continue;
            }
            if (! $prior || ! in_array($day->isoWeekday(), json_decode($prior->weekdays, true), true)) {
                yield $date => null;

                continue;
            }
            yield $date => $this->forDay([...json_decode($prior->shift_snapshot, true), 'id' => null, 'shift_id' => $prior->shift_id, 'work_date' => $date], $day->isoWeekday());
        }
    }

    private function forDay(array $schedule, int $weekday): array
    {
        $times = $schedule['daily_times'][$weekday] ?? [];
        unset($schedule['daily_times']);

        return [...$schedule, ...$times];
    }
}
