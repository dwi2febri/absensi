<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ActivityNotifications
{
    public function send(int $userId, string $eventType, string $title, string $body, ?string $subjectType = null, ?int $subjectId = null, ?string $eventKey = null): int
    {
        return DB::transaction(function () use ($userId, $eventType, $title, $body, $subjectType, $subjectId, $eventKey): int {
            $values = ['user_id' => $userId, 'event_type' => $eventType, 'title' => $title, 'body' => $body,
                'subject_type' => $subjectType, 'subject_id' => $subjectId,
                'push_requested_at' => app(PushDelivery::class)->enabled() ? now() : null,
                'event_key' => $eventKey !== null ? hash('sha256', $userId.':'.$eventKey) : null,
                'created_at' => now(), 'updated_at' => now()];
            if ($eventKey === null) {
                $id = DB::table('notifications')->insertGetId($values);
            } else {
                $created = DB::table('notifications')->insertOrIgnore($values);
                $id = (int) DB::table('notifications')->where('event_key', $values['event_key'])->value('id');
                if (! $created) {
                    return $id;
                }
            }
            app(PushDelivery::class)->schedule($id);

            return $id;
        });
    }

    /** @return array{title: string, body: string} */
    public function alert(string $eventType): array
    {
        $title = match ($eventType) {
            'announcement.published' => 'Pengumuman baru',
            'document.published' => 'Dokumen baru',
            'request.submitted' => 'Pengajuan baru',
            'request.next_approval' => 'Menunggu persetujuan Anda',
            'request.approved' => 'Pengajuan disetujui',
            'request.rejected' => 'Pengajuan ditolak',
            'request.cancelled' => 'Pengajuan dibatalkan',
            'request.leave_type_changed' => 'Jenis cuti diperbarui',
            'attendance.check-in' => 'Clock In berhasil',
            'attendance.check-out' => 'Clock Out berhasil',
            'security.password_changed' => 'Kata sandi diperbarui',
            'security.device_registered' => 'Perangkat baru terdaftar',
            'security.device_revoked' => 'Akses perangkat dicabut',
            'leave.balance_changed' => 'Saldo cuti diperbarui',
            'payslip.published' => 'Slip gaji tersedia',
            'reminder.check-in' => 'Pengingat Clock In',
            'reminder.check-out' => 'Pengingat Clock Out',
            'agenda.reminder' => 'Pengingat agenda',
            default => 'Informasi SEMAR',
        };

        return ['title' => $title, 'body' => $eventType === 'general'
            ? 'Ada pembaruan pengajuan. Buka SEMAR untuk melihat detail.'
            : 'Ada pembaruan untuk Anda. Buka SEMAR untuk melihat detail.'];
    }
}
