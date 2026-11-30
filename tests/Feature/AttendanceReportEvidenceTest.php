<?php

namespace Tests\Feature;

use App\Models\AttendanceEvent;
use App\Models\AttendanceLocation;
use App\Models\AttendanceSession;
use App\Models\Employee;
use App\Models\User;
use App\Services\AttendancePhotoStore;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttendanceReportEvidenceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function attendance(?float $score): array
    {
        $employee = Employee::factory()->create();
        $location = AttendanceLocation::factory()->create(['office_id' => $employee->office_id]);
        $session = AttendanceSession::create([
            'employee_id' => $employee->id, 'work_date' => '2026-11-30', 'status' => 'hadir',
            'check_in_at' => '2026-11-30 01:00:00', 'check_out_at' => '2026-11-30 09:00:00',
            'schedule_snapshot' => [], 'employee_snapshot' => ['office_id' => $employee->office_id, 'name' => $employee->name, 'nip' => $employee->nip, 'office_name' => 'Kantor uji'],
        ]);
        $event = AttendanceEvent::create([
            'attendance_session_id' => $session->id, 'attendance_location_id' => $location->id,
            'action' => 'check-in', 'server_time' => $session->check_in_at,
            'location_snapshot' => $location->toArray(), 'latitude' => -7.0, 'longitude' => 110.4,
            'accuracy_m' => 10, 'distance_m' => 5, 'face_result' => ['similarity_percent' => $score], 'device_id' => 'test-phone',
        ]);

        return [$session, $event];
    }

    public function test_detail_and_photo_require_office_scope_and_return_private_evidence(): void
    {
        [$session, $event] = $this->attendance(85.5);
        app(AttendancePhotoStore::class)->store($event->id, base64_encode(UploadedFile::fake()->image('selfie.jpg')->getContent()));
        $detailUrl = '/admin/attendance/'.$session->id.'/detail';
        $photoUrl = '/admin/attendance-events/'.$event->id.'/photo';
        $this->get($detailUrl)->assertRedirect('/login');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->getJson($detailUrl)->assertOk()->assertJsonPath('data.events.0.effective', true)
            ->assertJsonPath('data.events.0.similarity_percent', 85.5)->assertJsonPath('data.events.0.latitude', fn ($value) => (float) $value === -7.0)
            ->assertJsonPath('data.events.0.photo_url', url($photoUrl));
        $this->get($photoUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('Cache-Control', 'no-store, private');
        $scoped = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $this->actingAs($scoped)->getJson($detailUrl)->assertNotFound();
        $this->get($photoUrl)->assertNotFound();
        $employee = User::factory()->create(['role' => 'pegawai']);
        $this->actingAs($employee)->getJson($detailUrl)->assertForbidden();
        $this->get($photoUrl)->assertForbidden();
    }

    public function test_similarity_ranges_use_canonical_events_and_share_export_filtering(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $sessions = [];
        foreach ([0, 25, 50, 75, 100, null] as $score) {
            [$session, $event] = $this->attendance($score);
            $sessions[] = $session;
        }
        $firstEvent = AttendanceEvent::where('attendance_session_id', $sessions[0]->id)->firstOrFail();
        AttendanceEvent::create([...$firstEvent->except(['id', 'created_at', 'updated_at']), 'server_time' => '2026-11-30 02:00:00', 'face_result' => ['similarity_percent' => 99]]);
        $last = AttendanceEvent::where('attendance_session_id', $sessions[5]->id)->firstOrFail();
        AttendanceEvent::create([...$last->except(['id', 'created_at', 'updated_at']), 'action' => 'check-out', 'server_time' => $sessions[5]->check_out_at, 'face_result' => ['similarity_percent' => 60]]);
        AttendanceEvent::create([...$last->except(['id', 'created_at', 'updated_at']), 'face_result' => ['similarity_percent' => 99]]);
        $reports = app(ReportService::class);
        foreach ([0 => [0], 25 => [1], 50 => [2, 5], 75 => [3, 4]] as $range => $indexes) {
            $filters = ['from' => '2026-11-30', 'to' => '2026-11-30', 'similarity_range' => $range];
            $expected = collect($indexes)->map(fn ($index) => $sessions[$index]->id)->sort()->values()->all();
            $rows = $reports->paginateAttendance($admin, $filters);
            $this->assertSame($expected, $rows->pluck('id')->sort()->values()->all());
            $this->assertSame($expected, $reports->attendanceRows($admin, $filters)->pluck('id')->sort()->values()->all());
        }
        $this->actingAs($admin)->get('/admin/attendance?from=2026-11-30&to=2026-11-30&similarity_range=0')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('data.rows.total', 1));
        $this->get('/admin/attendance?similarity_range=20')->assertSessionHasErrors('similarity_range');
    }

    public function test_saved_attendance_photos_are_compact_and_keep_natural_proportions(): void
    {
        [, $event] = $this->attendance(90);
        $image = imagecreatetruecolor(960, 720);
        for ($y = 0; $y < 720; $y += 3) {
            for ($x = 0; $x < 960; $x += 3) {
                $color = (($x * 37 + $y * 19) % 256) << 16 | (($x * 11 + $y * 53) % 256) << 8 | (($x * 71 + $y * 7) % 256);
                imagefilledrectangle($image, $x, $y, $x + 2, $y + 2, $color);
            }
        }
        ob_start();
        imagejpeg($image, null, 95);
        $capture = ob_get_clean();
        app(AttendancePhotoStore::class)->store($event->id, base64_encode($capture));
        $photo = app(AttendancePhotoStore::class)->read($event->id);
        $this->assertLessThanOrEqual(48 * 1024, strlen($photo));
        $this->assertLessThan(strlen($capture), strlen($photo));
        [$width, $height] = getimagesizefromstring($photo);
        $this->assertLessThanOrEqual(480, max($width, $height));
        $this->assertEqualsWithDelta(4 / 3, $width / $height, 0.01);
    }
}
