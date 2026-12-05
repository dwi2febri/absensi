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

    public function range(Employee $employee, string $from, string $to): array
    {
        $manual = DB::table('work_schedules')->join('shifts', 'shifts.id', '=', 'work_schedules.shift_id')
            ->where('employee_id', $employee->id)->whereBetween('work_date', [$from, $to])
            ->select('work_schedules.id', 'work_date', 'shift_id', 'shifts.name', 'start_time', 'end_time', 'grace_minutes', 'daily_times')->get()->keyBy('work_date');
        $result = [];
        foreach ($this->workingDates($from, $to) as $date => $weekly) {
            if (isset($manual[$date])) {
                $schedule = (array) $manual[$date];
                $schedule['daily_times'] = json_decode($schedule['daily_times'] ?? 'null', true);
                $result[] = $this->forDay($schedule, CarbonImmutable::parse($date)->isoWeekday());
            } elseif ($weekly !== null) {
                $result[] = $weekly;
            }
        }

        return $result;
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
