<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PublishedPayslipNotifications
{
    public function publish(): void
    {
        $started = DB::table('application_settings')->where('key', 'activity_notifications_started_at')->value('value');
        if (! $started) {
            return;
        }
        $decoded = json_decode($started, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $started = $decoded;
        }
        if (! is_string($started) || $started === '') {
            return;
        }
        DB::table('payslips')->join('employees', 'employees.id', '=', 'payslips.employee_id')
            ->join('users', 'users.id', '=', 'employees.user_id')->where('employees.active', true)->where('users.active', true)
            ->whereBetween('payslips.published_at', [CarbonImmutable::parse($started)->utc(), now()])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('notifications')->whereColumn('notifications.subject_id', 'payslips.id')
                ->where('notifications.subject_type', 'payslip')->where('notifications.event_type', 'payslip.published'))
            ->orderBy('payslips.id')->limit(500)->get(['payslips.id', 'employees.user_id'])
            ->each(fn ($slip) => app(ActivityNotifications::class)->send((int) $slip->user_id, 'payslip.published', 'Slip gaji tersedia',
                'Slip gaji baru tersedia. Buka SEMAR untuk melihat detail.', 'payslip', (int) $slip->id, 'payslip:'.$slip->id));
    }
}
