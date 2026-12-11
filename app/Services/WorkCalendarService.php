<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

class WorkCalendarService
{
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
        $manual = DB::table('work_schedules')->join('shifts', 'shifts.id', '=', 'work_schedules.shift_id')
            ->where('employee_id', $employee->id)->whereBetween('work_date', [$from, $to])
            ->select('work_schedules.id', 'work_date', 'shift_id', 'shifts.name', 'start_time', 'end_time', 'grace_minutes', 'daily_times')->get()->keyBy('work_date');
        $result = [];
        $weeklyDates = iterator_to_array($this->workingDates($from, $to));
        $flexiblePositions = $includeFlexible ? $this->flexiblePositionsByDate($from, $to) : array_fill_keys(array_keys($weeklyDates), []);
        $position = mb_strtolower(trim($employee->position ?? ''));
        foreach ($flexiblePositions as $date => $positions) {
            if (in_array($position, $positions, true)) {
                $result[] = [
                    'id' => null, 'shift_id' => null, 'work_date' => $date, 'name' => 'Absen 24 jam',
                    'start_time' => '00:00:00', 'end_time' => '23:59:59', 'grace_minutes' => 0, 'flexible' => true,
                ];
            } elseif (! array_key_exists($date, $weeklyDates)) {
                continue;
            } elseif (isset($manual[$date])) {
                $schedule = (array) $manual[$date];
                $schedule['daily_times'] = json_decode($schedule['daily_times'] ?? 'null', true);
                $result[] = $this->forDay($schedule, CarbonImmutable::parse($date)->isoWeekday());
            } elseif ($weeklyDates[$date] !== null) {
                $result[] = $weeklyDates[$date];
            }
        }

        return $result;
    }

    /** @return array<string, list<string>> */
    public function flexiblePositionsByDate(string $from, string $to): array
    {
        $positions = DB::table('flexible_attendance_rules')->where('effective_from', '<', $from)
            ->orderByDesc('effective_from')->value('positions');
        $changes = DB::table('flexible_attendance_rules')->whereBetween('effective_from', [$from, $to])
            ->pluck('positions', 'effective_from');
        $byDate = [];
        $selected = json_decode($positions ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $date = $day->toDateString();
            if (isset($changes[$date])) {
                $selected = json_decode($changes[$date], true, flags: JSON_THROW_ON_ERROR);
            }
            $byDate[$date] = $selected;
        }

        return $byDate;
    }

    public function flexiblePositionSettings(): array
    {
        $today = today('Asia/Jakarta')->toDateString();
        $selected = $this->flexiblePositionsByDate($today, $today)[$today];
        $options = Employee::where('active', true)->whereNotNull('position')->distinct()->orderBy('position')->pluck('position')
            ->mapWithKeys(fn (string $title) => [mb_strtolower(trim($title)) => trim($title)])->except(['']);
        foreach ($selected as $position) {
            if (! $options->has($position)) {
                $options[$position] = $position;
            }
        }

        return [
            'selected' => $selected,
            'options' => $options->map(fn (string $label, string $value) => compact('label', 'value'))->values()->all(),
        ];
    }

    /** @param list<string> $positions */
    public function saveFlexiblePositions(User $actor, array $positions): void
    {
        $date = today('Asia/Jakarta')->toDateString();
        sort($positions);
        DB::transaction(function () use ($actor, $date, $positions): void {
            DB::table('flexible_attendance_rules')->upsert([
                ['effective_from' => $date, 'positions' => json_encode($positions, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()],
            ], ['effective_from'], ['positions', 'updated_at']);
            Access::audit($actor, 'schedule.flexible_positions', $date, ['positions' => $positions]);
        });
    }

    /** @return iterable<string, array|null> */
    public function workingDates(string $from, string $to): iterable
    {
        $prior = DB::table('weekly_schedule_activations')->where('effective_from', '<=', $from)->orderByDesc('effective_from')->first();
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
