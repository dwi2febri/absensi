<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MobileRequestDecisionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_employee_receives_latest_rejection_note_only_for_own_rejected_requests(): void
    {
        $employee = Employee::factory()->create();
        $other = Employee::factory()->create();
        $admin = User::factory()->create(['role' => 'super_admin']);
        $requests = [];
        foreach ([[$employee, 'rejected'], [$employee, 'submitted'], [$other, 'rejected']] as [$owner, $status]) {
            $request = EmployeeRequest::create([
                'employee_id' => $owner->id, 'office_id' => $owner->office_id, 'approver_id' => $admin->id,
                'type' => 'sakit', 'status' => $status, 'start_date' => '2026-12-01', 'end_date' => '2026-12-01',
                'duration' => 1, 'reason' => 'Istirahat',
            ]);
            foreach (['Catatan lama', 'Surat dokter belum sesuai. Mohon ajukan ulang.'] as $note) {
                DB::table('approval_actions')->insert([
                    'employee_request_id' => $request->id, 'user_id' => $admin->id,
                    'decision' => 'rejected', 'note' => $note, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $requests[] = $request;
        }
        $token = User::findOrFail($employee->user_id)->createToken('mobile')->plainTextToken;
        $rows = collect($this->withToken($token)->getJson('/api/v1/requests')->assertOk()->assertJsonCount(2, 'data')->json('data'))->keyBy('id');
        $this->assertSame('Surat dokter belum sesuai. Mohon ajukan ulang.', $rows[$requests[0]->id]['rejection_reason']);
        $this->assertNull($rows[$requests[1]->id]['rejection_reason']);
        $this->assertFalse($rows->has($requests[2]->id));
        $this->assertArrayNotHasKey('attachment_path', $rows[$requests[0]->id]);
    }
}
