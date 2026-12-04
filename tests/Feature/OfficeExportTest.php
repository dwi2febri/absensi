<?php

namespace Tests\Feature;

use App\Models\AttendanceLocation;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class OfficeExportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_export_preserves_codes_and_includes_location_details_with_filters(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $office = Office::factory()->create(['code' => '000001', 'name' => '=Kantor contoh']);
        AttendanceLocation::factory()->create(['office_id' => $office->id, 'requires_review' => false, 'latitude' => -7.1]);
        AttendanceLocation::factory()->create(['office_id' => $office->id, 'assignment_only' => true, 'name' => 'Acara privat']);
        Office::factory()->create(['name' => 'Kantor lainnya']);
        $response = $this->actingAs($admin)->get('/admin/offices/export?q=contoh&location_status=ready');
        $response->assertOk()->assertDownload('cabang-dan-kantor.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'office-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame(2, $sheet->getHighestRow());
            $this->assertSame('000001', $sheet->getCell('A2')->getValue());
            $this->assertSame('=Kantor contoh', $sheet->getCell('B2')->getValue());
            $this->assertSame('s', $sheet->getCell('B2')->getDataType());
            $this->assertSame('-7.1', $sheet->getCell('I2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_export_is_scoped_to_authorized_offices(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'all_offices' => false]);
        $office = Office::factory()->create(['name' => 'Visible office']);
        Office::factory()->create(['name' => 'Hidden office']);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $office->id]);
        $response = $this->actingAs($admin)->get('/admin/offices/export?location_status=missing');
        $path = tempnam(sys_get_temp_dir(), 'office-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $this->assertSame(2, $book->getActiveSheet()->getHighestRow());
            $this->assertSame('Visible office', $book->getActiveSheet()->getCell('B2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_employee_and_guest_cannot_export_offices(): void
    {
        $this->get('/admin/offices/export')->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['role' => 'pegawai']))->get('/admin/offices/export')->assertForbidden();
    }
}
