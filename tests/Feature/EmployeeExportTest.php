<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class EmployeeExportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_export_includes_all_filtered_employees_in_scope_and_preserves_text_cells(): void
    {
        $admin = User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]);
        $office = Office::factory()->create(['code' => '000001']);
        DB::table('user_offices')->insert(['user_id' => $admin->id, 'office_id' => $office->id]);
        Employee::factory()->count(15)->create(['name' => 'Pegawai Uji', 'office_id' => $office->id, 'position' => 'Staf']);
        Employee::factory()->create(['name' => '=A Pegawai Uji', 'nip' => '000123', 'simpeg_id' => 'api:00123', 'phone' => '08123456789', 'office_id' => $office->id, 'position' => 'Staf']);
        Employee::factory()->create(['name' => 'Pegawai Uji Nonaktif', 'office_id' => $office->id, 'position' => 'Staf', 'active' => false]);
        Employee::factory()->create(['name' => 'Pegawai Uji Jabatan Lain', 'office_id' => $office->id, 'position' => 'Manajer']);
        Employee::factory()->create(['name' => 'Pegawai Uji Luar Kantor', 'position' => 'Staf']);

        $response = $this->actingAs($admin)->get(route('employees.export', ['q' => 'Pegawai Uji', 'position' => 'Staf', 'per_page' => 15, 'page' => 2]));
        $response->assertOk()->assertDownload('data-pegawai-'.today('Asia/Jakarta')->toDateString().'.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'employee-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame(17, $sheet->getHighestRow());
            $this->assertSame(['=A Pegawai Uji', '000123', '00123', '000001'], $sheet->rangeToArray('A2:D2')[0]);
            $this->assertSame('s', $sheet->getCell('A2')->getDataType());
            $this->assertSame('08123456789', $sheet->getCell('J2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }

        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'employee.export']);
    }

    public function test_employee_and_guest_cannot_export_the_directory(): void
    {
        $this->get(route('employees.export'))->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['role' => 'pegawai']))->get(route('employees.export'))->assertForbidden();
    }
}
