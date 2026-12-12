<?php

namespace Tests\Feature;

use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceSession;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\LocationAssignment;
use App\Models\Office;
use App\Models\Shift;
use App\Models\User;
use App\Services\AttendancePhotoStore;
use App\Services\StorageManager;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StorageManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function photo(?Office $office = null, string $action = 'check-in'): AttendanceEvent
    {
        $employee = Employee::factory()->create($office ? ['office_id' => $office->id] : []);
        $location = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-12-07', 'status' => 'hadir',
            'check_in_at' => '2026-12-07 00:45:00', 'schedule_snapshot' => [],
            'employee_snapshot' => ['office_id' => $employee->office_id, 'name' => $employee->name, 'nip' => $employee->nip],
        ]);
        $event = AttendanceEvent::create([
            'attendance_session_id' => $session->id, 'attendance_location_id' => $location->id,
            'action' => $action, 'server_time' => $session->check_in_at,
            'location_snapshot' => $location->toArray(), 'latitude' => -7, 'longitude' => 110,
            'accuracy_m' => 10, 'distance_m' => 5, 'face_result' => ['similarity_percent' => 95], 'device_id' => 'phone',
        ]);
        app(AttendancePhotoStore::class)->store($event->id, base64_encode(UploadedFile::fake()->image('selfie.jpg')->getContent()));

        return $event;
    }

    private function action(string $operation, array $items): TestResponse
    {
        return $this->from('/admin/storage')->post('/admin/storage/actions', ['operation' => $operation, 'items' => $items, 'confirmed' => true]);
    }

    public function test_attendance_documents_filter_by_historical_branch_cash_office_and_action(): void
    {
        $this->withoutVite();
        $branch = Branch::create(['code' => '901', 'name' => 'Cabang Uji']);
        $cashOffice = Office::factory()->create(['branch_id' => $branch->id, 'type' => 'KK']);
        $mainOffice = Office::factory()->create(['branch_id' => $branch->id, 'type' => 'KC']);
        $cashCheckout = $this->photo($cashOffice, 'check-out');
        $this->photo($cashOffice);
        $this->photo($mainOffice, 'check-out');
        $this->photo(action: 'check-out');
        $employeeId = AttendanceSession::findOrFail($cashCheckout->attendance_session_id)->employee_id;
        Employee::whereKey($employeeId)->update(['office_id' => $mainOffice->id]);

        $filter = '/admin/storage?branch_id='.$branch->id.'&storage_action=check-out';
        $this->actingAs(User::factory()->create(['role' => 'super_admin']))->get($filter)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 2));
        $this->get($filter.'&office_id='.$cashOffice->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1)
                ->where('data.rows.data.0.id', $cashCheckout->id)->where('data.rows.data.0.action', 'check-out'));
    }

    public function test_request_documents_lists_legacy_and_indexed_files_in_the_filtered_office_scope(): void
    {
        $this->withoutVite();
        $branch = Branch::create(['code' => '901', 'name' => 'Cabang Uji']);
        $office = Office::factory()->create(['branch_id' => $branch->id, 'type' => 'KK']);
        $otherCashOffice = Office::factory()->create(['branch_id' => $branch->id, 'type' => 'KK']);
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert([
            ['user_id' => $admin->id, 'office_id' => $office->id],
            ['user_id' => $admin->id, 'office_id' => $otherCashOffice->id],
        ]);
        $employee = Employee::factory()->create(['office_id' => $otherCashOffice->id]);
        $base = [
            'employee_id' => $employee->id, 'office_id' => $office->id, 'approver_id' => $admin->id,
            'type' => 'cuti', 'start_date' => '2026-12-12', 'end_date' => '2026-12-12', 'duration' => 1, 'reason' => 'Uji',
        ];
        $request = EmployeeRequest::create([
            ...$base, 'attachment_name' => 'surat.pdf', 'attachment_path' => 'private-upload/surat.pdf',
            'attachments' => [['path' => 'private-upload/bukti.jpg', 'name' => 'bukti.jpg', 'size' => 200]],
        ]);
        EmployeeRequest::create([...$base, 'attachments' => []]);
        EmployeeRequest::create([...$base, 'office_id' => $otherCashOffice->id, 'attachment_name' => 'lain.pdf', 'attachment_path' => 'private-upload/lain.pdf']);
        $outside = Office::factory()->create(['branch_id' => $branch->id, 'type' => 'KK']);
        EmployeeRequest::create([...$base, 'office_id' => $outside->id, 'attachment_name' => 'luar.pdf', 'attachment_path' => 'private-upload/luar.pdf']);

        $filter = '/admin/storage?storage_tab=requests&branch_id='.$branch->id;
        $this->actingAs($admin)->get($filter)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 2));
        $this->get($filter.'&office_id='.$office->id.'&q=ignored&storage_action=check-out')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('data.tab', 'requests')->where('data.rows.total', 1)
                ->where('data.rows.data.0.office_name', $office->name)
                ->where('data.rows.data.0.files', [
                    ['name' => 'surat.pdf', 'url' => '/admin/requests/'.$request->id.'/attachment'],
                    ['name' => 'bukti.jpg', 'url' => '/admin/requests/'.$request->id.'/attachment/0'],
                ])->missing('data.rows.data.0.attachment_path'));
    }

    public function test_photo_can_be_recycled_previewed_and_restored_without_changing_attendance(): void
    {
        $this->withoutVite();
        $event = $this->photo();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->get('/admin/storage')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('page', 'storage')->where('data.summary.photos', 1)->where('data.rows.data.0.id', $event->id)
            ->where('data.rows.data.0.captured_at', '2026-12-07T00:45:00.000000Z')
            ->missing('data.rows.data.0.encrypted_photo'));
        $original = app(AttendancePhotoStore::class)->read($event->id);
        $this->action('trash', ['photo:'.$event->id])->assertSessionHasNoErrors()->assertRedirect('/admin/storage');
        $this->assertNull(app(AttendancePhotoStore::class)->read($event->id));
        $this->assertDatabaseHas('attendance_events', ['id' => $event->id]);
        $this->assertDatabaseHas('attendance_sessions', ['id' => $event->attendance_session_id, 'check_in_at' => '2026-12-07 00:45:00']);
        $this->get('/admin/attendance-events/'.$event->id.'/photo')->assertNotFound();
        $this->get('/admin/storage/photos/'.$event->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/admin/storage?storage_tab=recycle')->assertInertia(fn (Assert $page) => $page
            ->where('data.summary.photos', 0)->where('data.summary.recycled', 1)->where('data.rows.data.0.kind', 'photo'));
        $this->action('restore', ['photo:'.$event->id])->assertSessionHasNoErrors();
        $this->assertSame($original, app(AttendancePhotoStore::class)->read($event->id));
        $this->get('/admin/storage/photos/'.$event->id)->assertNotFound();
    }

    public function test_photo_and_recycle_dates_remain_correct_at_midnight_in_wib(): void
    {
        $this->withoutVite();
        $event = $this->photo();
        $event->update(['server_time' => '2026-12-06 17:36:00']);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->get('/admin/storage?from=2026-12-07&to=2026-12-07')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.captured_at', '2026-12-06T17:36:00.000000Z'));

        $this->travelTo(CarbonImmutable::parse('2026-12-06 18:00:00', 'UTC'));
        $this->action('trash', ['photo:'.$event->id])->assertSessionHasNoErrors();
        $this->get('/admin/storage?storage_tab=recycle&from=2026-12-07&to=2026-12-07')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 1)->where('data.rows.data.0.deleted_at', '2026-12-06T18:00:00.000000Z'));
        $this->get('/admin/storage?storage_tab=recycle&from=2026-12-06&to=2026-12-06')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('data.rows.total', 0));
        $this->travelBack();
    }

    public function test_multiple_photos_can_be_permanently_deleted_only_after_recycling(): void
    {
        $one = $this->photo();
        $two = $this->photo();
        $keys = ['photo:'.$one->id, 'photo:'.$two->id];
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->action('purge', $keys)->assertNotFound();
        $this->assertDatabaseCount('attendance_event_photos', 2);
        $this->action('trash', $keys)->assertSessionHasNoErrors();
        $this->action('purge', $keys)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendance_event_photos', 0);
        $this->assertDatabaseCount('attendance_events', 2);
        $this->assertDatabaseCount('attendance_sessions', 2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'storage.purge', 'subject' => $keys[0]]);
        $this->action('restore', $keys)->assertNotFound();
    }

    public function test_storage_is_admin_only_and_bulk_mutations_are_scoped_and_atomic(): void
    {
        $this->withoutVite();
        $one = $this->photo();
        $two = $this->photo();
        $this->get('/admin/storage')->assertRedirect('/login');
        foreach (['pegawai', 'admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'all_offices' => true]));
            $this->get('/admin/storage')->assertForbidden();
            $this->action('trash', ['photo:'.$one->id])->assertForbidden();
            $this->get('/admin/storage/photos/'.$one->id)->assertForbidden();
        }
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $officeId = AttendanceSession::findOrFail($one->attendance_session_id)->employee_snapshot['office_id'];
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $officeId]);
        $this->actingAs($admin)->get('/admin/storage')->assertInertia(fn (Assert $page) => $page->where('data.summary.photos', 1)->where('data.rows.total', 1));
        $this->action('trash', ['photo:'.$one->id, 'photo:'.$two->id])->assertNotFound();
        $this->assertDatabaseHas('attendance_event_photos', ['attendance_event_id' => $one->id, 'deleted_at' => null]);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->action('trash', ['photo:'.$two->id]);
        $this->actingAs($admin)->get('/admin/storage/photos/'.$two->id)->assertNotFound();
        $this->action('restore', ['photo:'.$two->id])->assertNotFound();
        $this->action('purge', ['photo:'.$two->id])->assertNotFound();
    }

    public function test_existing_deleted_offices_and_patterns_are_available_and_can_be_restored(): void
    {
        $this->withoutVite();
        $office = Office::factory()->create();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->delete('/admin/offices/'.$office->id)->assertSessionHasNoErrors();
        $shift = Shift::create(['name' => 'Jadwal lama', 'start_time' => '07:45', 'end_time' => '17:00', 'grace_minutes' => 0]);
        $this->delete('/admin/shifts/'.$shift->id)->assertSessionHasNoErrors();
        $this->get('/admin/storage?storage_tab=recycle')->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 2));
        $this->action('restore', ['office:'.$office->id, 'shift:'.$shift->id])->assertSessionHasNoErrors();
        $this->assertNotNull(Office::find($office->id));
        $this->assertFalse($office->fresh()->active);
        $this->assertNotNull(Shift::find($shift->id));
    }

    public function test_permanent_deletion_of_a_referenced_office_is_blocked(): void
    {
        $event = $this->photo();
        $office = Office::findOrFail(AttendanceSession::findOrFail($event->attendance_session_id)->employee_snapshot['office_id']);
        $office->delete();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->action('purge', ['office:'.$office->id])->assertSessionHasErrors('items');
        $this->assertSoftDeleted($office);
        $this->assertDatabaseHas('attendance_events', ['id' => $event->id]);
    }

    public function test_actions_require_confirmation_and_allowlisted_ids(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->post('/admin/storage/actions', ['operation' => 'purge', 'items' => ['users:1']])->assertSessionHasErrors(['confirmed', 'items.0']);
        $this->action('trash', [])->assertSessionHasErrors('items');
    }

    public function test_bulk_purge_deletes_eligible_data_and_reports_protected_records(): void
    {
        $event = $this->photo();
        $office = Office::findOrFail(AttendanceSession::findOrFail($event->attendance_session_id)->employee_snapshot['office_id']);
        $office->delete();
        $unusedOffice = Office::factory()->create();
        $unusedLocation = AttendanceLocation::factory()->create(['office_id' => $unusedOffice->id]);
        $unusedOffice->delete();
        $unusedShift = Shift::create(['name' => 'Jadwal percobaan', 'start_time' => '07:45', 'end_time' => '12:00', 'grace_minutes' => 0]);
        $unusedShift->delete();
        $usedShift = Shift::create(['name' => 'Jadwal dalam riwayat', 'start_time' => '07:45', 'end_time' => '17:00', 'grace_minutes' => 0]);
        DB::table('work_schedules')->insert(['employee_id' => AttendanceSession::findOrFail($event->attendance_session_id)->employee_id, 'shift_id' => $usedShift->id, 'work_date' => '2026-12-07']);
        $usedShift->delete();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->action('trash', ['photo:'.$event->id])->assertSessionHasNoErrors();

        $this->action('purge', ['office:'.$office->id, 'photo:'.$event->id, 'shift:'.$usedShift->id, 'office:'.$unusedOffice->id, 'shift:'.$unusedShift->id])
            ->assertRedirect('/admin/storage')->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn (string $message) => str_contains($message, '3 data dihapus permanen; 2 data dilewati.') && str_contains($message, $office->name) && str_contains($message, $usedShift->name));

        $this->assertDatabaseMissing('attendance_event_photos', ['attendance_event_id' => $event->id]);
        $this->assertDatabaseMissing('offices', ['id' => $unusedOffice->id]);
        $this->assertDatabaseMissing('attendance_locations', ['id' => $unusedLocation->id]);
        $this->assertDatabaseMissing('shifts', ['id' => $unusedShift->id]);
        $this->assertSoftDeleted($office);
        $this->assertSoftDeleted($usedShift);
        $this->assertDatabaseHas('attendance_events', ['id' => $event->id]);
        $this->assertDatabaseHas('attendance_sessions', ['id' => $event->attendance_session_id, 'check_in_at' => '2026-12-07 00:45:00']);
        $this->assertDatabaseHas('work_schedules', ['shift_id' => $usedShift->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'storage.purge', 'subject' => 'photo:'.$event->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'storage.purge', 'subject' => 'office:'.$office->id]);
    }

    public function test_office_with_a_location_assigned_to_another_office_employee_cannot_be_purged(): void
    {
        $office = Office::factory()->create();
        $location = AttendanceLocation::factory()->create(['office_id' => $office->id]);
        $employee = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $assignment = LocationAssignment::create(['employee_id' => $employee->id, 'attendance_location_id' => $location->id, 'valid_from' => '2026-12-10', 'allow_check_in' => true, 'allow_check_out' => true, 'assigned_by' => $admin->id, 'assignment_reason' => 'Acara']);
        $office->delete();
        $this->actingAs($admin);

        $this->action('purge', ['office:'.$office->id])->assertSessionHasErrors('items');
        $this->assertSoftDeleted($office);
        $this->assertDatabaseHas('attendance_locations', ['id' => $location->id]);

        app(StorageManager::class)->archiveAssignment($assignment, $employee->office_id, $employee->name);
        $assignment->delete();
        $this->action('purge', ['office:'.$office->id])->assertSessionHasErrors('items');
        $this->assertSoftDeleted($office);
        $this->assertDatabaseHas('attendance_locations', ['id' => $location->id]);
    }

    public function test_out_of_scope_purge_rolls_back_other_selected_deletions(): void
    {
        $one = $this->photo();
        $two = $this->photo();
        $this->actingAs(User::factory()->create(['role' => 'super_admin']));
        $this->action('trash', ['photo:'.$one->id, 'photo:'.$two->id])->assertSessionHasNoErrors();
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => AttendanceSession::findOrFail($one->attendance_session_id)->employee_snapshot['office_id']]);
        $this->actingAs($admin);

        $this->action('purge', ['photo:'.$one->id, 'photo:'.$two->id])->assertNotFound();
        $this->assertDatabaseCount('attendance_event_photos', 2);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'storage.purge', 'subject' => 'photo:'.$one->id]);
    }

    public function test_archived_location_assignment_can_be_restored(): void
    {
        $employee = Employee::factory()->create();
        $location = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $assignment = LocationAssignment::create(['employee_id' => $employee->id, 'attendance_location_id' => $location->id, 'valid_from' => '2026-12-10', 'allow_check_in' => true, 'allow_check_out' => true, 'assigned_by' => $admin->id, 'assignment_reason' => 'Acara']);
        app(StorageManager::class)->archiveAssignment($assignment, $employee->office_id, $employee->name);
        $id = DB::table('recycled_records')->value('id');
        $assignment->delete();
        $this->actingAs($admin);
        $this->action('restore', ['assignment:'.$id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employee_attendance_locations', ['id' => $assignment->id, 'employee_id' => $employee->id]);
        $this->assertDatabaseCount('recycled_records', 0);
    }
}
