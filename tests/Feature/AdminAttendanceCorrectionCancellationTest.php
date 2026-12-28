<?php

namespace Tests\Feature;

use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use App\Services\AttendancePhotoStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminAttendanceCorrectionCancellationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function attendance(?string $entry = '00:47:00', ?string $exit = null, bool $camera = true): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-28 18:00', 'Asia/Jakarta'));
        $employee = Employee::factory()->create();
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-28',
            'check_in_at' => $entry ? '2026-12-28 '.$entry : null,
            'check_out_at' => $exit ? '2026-12-28 '.$exit : null,
            'late_minutes' => $entry ? 2 : 0, 'status' => $entry ? 'terlambat' : 'alpha',
            'schedule_snapshot' => ['start' => '2026-12-28T07:45:00+07:00', 'end' => '2026-12-28T16:00:00+07:00', 'grace_minutes' => 0],
            'employee_snapshot' => ['office_id' => $employee->office_id, 'name' => $employee->name, 'nip' => $employee->nip],
        ]);
        $event = null;
        if ($camera) {
            $location = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
            $event = AttendanceEvent::create([
                'attendance_session_id' => $session->id, 'attendance_location_id' => $location->id,
                'action' => 'check-in', 'server_time' => '2026-12-28 00:47:00',
                'location_snapshot' => $location->toArray(), 'latitude' => -7, 'longitude' => 110.4,
                'accuracy_m' => 10, 'distance_m' => 5, 'face_result' => ['similarity_percent' => 75], 'device_id' => 'test-phone',
            ]);
        }

        return [$session, $event];
    }

    private function correct(AttendanceSession $session, ?string $entry = '07:45', ?string $exit = null): AuditLog
    {
        $this->put('/admin/attendance/'.$session->id.'/times', [
            'check_in_date' => '2026-12-28', 'check_in_time' => $entry,
            'check_out_date' => '2026-12-28', 'check_out_time' => $exit, 'reason' => 'Koreksi admin untuk pengujian.',
        ])->assertSessionHasNoErrors();

        return AuditLog::where('subject', (string) $session->id)->latest('id')->firstOrFail();
    }

    private function cancel(AttendanceSession $session, AuditLog $audit, string $clock = 'check-in'): TestResponse
    {
        return $this->from('/admin/attendance')->post('/admin/attendance/'.$session->id.'/cancel-correction', [
            'clock' => $clock, 'correction_id' => $audit->id, 'reason' => 'Gunakan kembali catatan asli.',
        ]);
    }

    public function test_cancellation_restores_camera_time_recalculates_lateness_and_keeps_photo_and_audit(): void
    {
        [$session, $event] = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        app(AttendancePhotoStore::class)->store($event->id, base64_encode(UploadedFile::fake()->image('selfie.jpg')->getContent()));
        $audit = $this->correct($session);
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.correction_id', $audit->id);

        $this->cancel($session, $audit)->assertRedirect('/admin/attendance')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:47:00', 'late_minutes' => 2, 'status' => 'terlambat']);
        $this->assertDatabaseHas('attendance_events', ['id' => $event->id, 'server_time' => '2026-12-28 00:47:00']);
        $this->assertDatabaseCount('attendance_events', 1);
        $this->assertDatabaseCount('audit_logs', 2);
        $cancellation = AuditLog::latest('id')->firstOrFail();
        $this->assertSame($audit->id, $cancellation->changes['cancelled_correction_id']);
        $this->assertSame('admin_cancel', $cancellation->changes['source']);
        $this->assertSame('Gunakan kembali catatan asli.', $cancellation->changes['reason']);
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.source', 'camera')->assertJsonPath('data.clocks.check-in.correction_id', null)
            ->assertJsonPath('data.events.0.effective', true)->assertJsonPath('data.events.0.similarity_percent', 75)
            ->assertJsonPath('data.events.0.photo_url', url('/admin/attendance-events/'.$event->id.'/photo'));
        $this->get('/admin/attendance-events/'.$event->id.'/photo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_admin_added_clock_falls_back_to_camera_capture_when_previous_time_was_empty(): void
    {
        [$session] = $this->attendance(entry: null);
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => true]));
        $audit = $this->correct($session);

        $this->cancel($session, $audit)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:47:00']);
    }

    public function test_cancellation_restores_empty_attendance_when_no_camera_capture_exists(): void
    {
        [$session] = $this->attendance(entry: null, camera: false);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session);

        $this->cancel($session, $audit)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => null, 'check_out_at' => null, 'late_minutes' => 0, 'early_minutes' => 0, 'status' => 'alpha']);
    }

    public function test_each_clock_can_be_cancelled_without_changing_the_other_clock(): void
    {
        [$session] = $this->attendance(exit: '08:55:00');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session, exit: '16:00');

        $this->cancel($session, $audit)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:47:00', 'check_out_at' => '2026-12-28 09:00:00', 'early_minutes' => 0]);
        $this->cancel($session, $audit, 'check-out')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:47:00', 'check_out_at' => '2026-12-28 08:55:00', 'early_minutes' => 5]);
    }

    public function test_repeated_corrections_can_be_undone_in_order_and_cannot_be_replayed(): void
    {
        [$session] = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $first = $this->correct($session);
        $second = $this->correct($session, '07:40');

        $this->cancel($session, $first)->assertSessionHasErrors('operation');
        $this->cancel($session, $second)->assertSessionHasNoErrors();
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.correction_id', $first->id)
            ->assertJsonPath('data.clocks.check-in.source', 'admin');
        $this->cancel($session, $second)->assertSessionHasErrors('operation');
        $this->cancel($session, $first)->assertSessionHasNoErrors();
        $this->cancel($session, $first)->assertSessionHasErrors('operation');

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:47:00']);
        $this->assertDatabaseCount('audit_logs', 4);
    }

    public function test_cancellation_cannot_undo_approved_requests_or_another_sessions_correction(): void
    {
        [$session] = $this->attendance();
        [$other] = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $otherCorrection = $this->correct($other);
        $session->update(['check_in_at' => '2026-12-28 00:45:00']);
        $requestCorrection = AuditLog::create(['action' => 'attendance.correct', 'subject' => (string) $session->id, 'changes' => [
            'source' => 'request', 'request_id' => 123,
            'before' => ['check_in_at' => '2026-12-28T00:47:00Z'], 'after' => ['check_in_at' => '2026-12-28T00:45:00Z'],
        ]]);

        $this->cancel($session, $otherCorrection)->assertSessionHasErrors('operation');
        $this->cancel($session, $requestCorrection)->assertSessionHasErrors('operation');

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:45:00']);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_cancellation_requires_authorized_role_and_office_scope(): void
    {
        [$session] = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session);
        foreach (['admin', 'pegawai'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'all_offices' => true]));
            $this->cancel($session, $audit)->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]));
        $this->cancel($session, $audit)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->cancel($session, $audit)->assertRedirect('/login');

        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_cancelling_a_removed_clock_restores_it_without_touching_clock_out(): void
    {
        [$session] = $this->attendance(exit: '09:00:00');
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session, entry: null, exit: '16:00');
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.time', null)
            ->assertJsonPath('data.clocks.check-in.correction_id', $audit->id);

        $this->cancel($session, $audit)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:47:00', 'check_out_at' => '2026-12-28 09:00:00']);
    }

    public function test_restoring_a_previous_request_keeps_its_source_and_monitor_has_no_cancel_button(): void
    {
        [$session] = $this->attendance(camera: false);
        AuditLog::create(['action' => 'attendance.correct', 'subject' => (string) $session->id, 'changes' => [
            'request_id' => 123, 'before' => ['check_in_at' => null], 'after' => ['check_in_at' => '2026-12-28T00:47:00Z'],
        ]]);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'all_offices' => true]));
        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.correction_id', null);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));

        $this->cancel($session, $audit)->assertSessionHasNoErrors();

        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.source', 'request')
            ->assertJsonPath('data.clocks.check-in.correction_id', null);
        $this->assertDatabaseCount('audit_logs', 3);
    }

    public function test_cancellation_rejects_restored_clock_that_would_conflict_with_the_other_clock(): void
    {
        [$session] = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session, entry: '07:40', exit: '07:46');

        $this->cancel($session, $audit)->assertSessionHasErrors('operation');

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:40:00', 'check_out_at' => '2026-12-28 00:46:00']);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_legacy_admin_audit_without_source_has_cancel_button_and_restores_original_clock(): void
    {
        [$session] = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session);
        $changes = $audit->getAttribute('changes');
        unset($changes['source']);
        $audit->update(['changes' => $changes]);

        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.source', 'admin')
            ->assertJsonPath('data.clocks.check-in.correction_id', $audit->id);
        $this->cancel($session, $audit)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:47:00']);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_legacy_request_without_source_still_cannot_be_cancelled_as_admin_correction(): void
    {
        [$session] = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session);
        $changes = $audit->getAttribute('changes');
        unset($changes['source']);
        $changes['request_id'] = 123;
        $audit->update(['changes' => $changes]);

        $this->getJson('/admin/attendance/'.$session->id.'/detail')->assertOk()
            ->assertJsonPath('data.clocks.check-in.source', 'request')
            ->assertJsonPath('data.clocks.check-in.correction_id', null);
        $this->cancel($session, $audit)->assertSessionHasErrors('operation');

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:45:00']);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_cancellation_validates_clock_correction_identifier_and_reason(): void
    {
        [$session] = $this->attendance();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $audit = $this->correct($session);
        $valid = ['clock' => 'check-in', 'correction_id' => $audit->id, 'reason' => 'Batalkan koreksi.'];
        foreach ([['clock' => 'status'], ['correction_id' => 0], ['reason' => ''], ['reason' => str_repeat('x', 1001)]] as $invalid) {
            $this->post('/admin/attendance/'.$session->id.'/cancel-correction', [...$valid, ...$invalid])->assertSessionHasErrors(array_key_first($invalid));
        }

        $this->assertDatabaseHas('attendance_sessions', ['id' => $session->id, 'check_in_at' => '2026-12-28 00:45:00']);
        $this->assertDatabaseCount('audit_logs', 1);
    }
}
