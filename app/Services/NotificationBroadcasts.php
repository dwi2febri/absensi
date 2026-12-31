<?php

namespace App\Services;

use App\Jobs\PublishActivityNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class NotificationBroadcasts
{
    public function publish(string $subjectType, int $subjectId): void
    {
        if (! in_array($subjectType, ['announcement', 'document'], true)) {
            throw new RuntimeException('Unsupported notification publication.');
        }
        DB::table('notification_broadcasts')->insertOrIgnore([
            'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'max_employee_id' => (int) DB::table('employees')->max('id'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = (int) DB::table('notification_broadcasts')->where('subject_type', $subjectType)->where('subject_id', $subjectId)->value('id');
        DB::afterCommit(function () use ($id): void {
            try {
                $this->dispatch($id);
            } catch (Throwable) {
                try {
                    Log::warning('Notification publication deferred.', ['publication_id' => $id]);
                } catch (Throwable) {
                }
            }
        });
    }

    public function dispatchPending(): void
    {
        DB::table('notification_broadcasts')->where('status', 'pending')->orderBy('id')->limit(500)->get(['id'])->each(fn ($row) => $this->dispatch((int) $row->id));
    }

    private function dispatch(int $id): void
    {
        $connection = config('services.apns.queue_connection');
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
            throw new RuntimeException('Notifications require an asynchronous queue.');
        }
        PublishActivityNotifications::dispatch($id)->onConnection($connection)->onQueue('push')->afterCommit();
    }

    public function processBatch(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $publication = DB::table('notification_broadcasts')->where('id', $id)->lockForUpdate()->first();
            if (! $publication || $publication->status !== 'pending') {
                return false;
            }
            $source = DB::table($publication->subject_type === 'announcement' ? 'announcements' : 'documents')->where('id', $publication->subject_id)->sharedLock()->first();
            if (! $source) {
                DB::table('notification_broadcasts')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);

                return false;
            }
            $employees = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
                ->where('employees.active', true)->where('users.active', true)
                ->where('employees.id', '>', $publication->last_employee_id)->where('employees.id', '<=', $publication->max_employee_id)
                ->when($publication->subject_type === 'document' && $source->employee_id !== null,
                    fn ($q) => $q->where('employees.id', $source->employee_id),
                    fn ($q) => $q->when($source->office_id !== null, fn ($q) => $q->where('employees.office_id', $source->office_id)))
                ->orderBy('employees.id')->limit(100)->get(['employees.id', 'employees.user_id']);
            foreach ($employees as $employee) {
                app(ActivityNotifications::class)->send((int) $employee->user_id, $publication->subject_type.'.published',
                    $publication->subject_type === 'announcement' ? 'Pengumuman baru' : 'Dokumen baru',
                    'Ada informasi baru untuk Anda. Buka SEMAR untuk melihat detail.', $publication->subject_type, (int) $source->id,
                    $publication->subject_type.':'.$source->id);
            }
            $more = $employees->count() === 100;
            DB::table('notification_broadcasts')->where('id', $id)->update([
                'last_employee_id' => $employees->last()?->id ?? $publication->last_employee_id,
                'status' => $more ? 'pending' : 'completed', 'updated_at' => now(),
            ]);

            return $more;
        }, 3);
    }

    public function visibleTo(object $notification, int $userId): bool
    {
        if (($notification->subject_type ?? null) === 'payslip') {
            return DB::table('payslips')->join('employees', 'employees.id', '=', 'payslips.employee_id')
                ->where('payslips.id', $notification->subject_id)->where('employees.user_id', $userId)
                ->whereNotNull('payslips.published_at')->where('payslips.published_at', '<=', now())->exists();
        }
        if (! in_array($notification->subject_type ?? null, ['announcement', 'document'], true)) {
            return true;
        }
        $employee = DB::table('employees')->where('user_id', $userId)->where('active', true)->first();
        $source = DB::table($notification->subject_type === 'announcement' ? 'announcements' : 'documents')->find($notification->subject_id);
        if (! $employee || ! $source) {
            return false;
        }
        if ($notification->subject_type === 'document' && $source->employee_id !== null) {
            return (int) $source->employee_id === (int) $employee->id;
        }

        return $source->office_id === null || (int) $source->office_id === (int) $employee->office_id;
    }
}
