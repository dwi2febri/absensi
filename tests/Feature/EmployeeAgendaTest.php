<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class EmployeeAgendaTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function token(Employee $employee): string
    {
        return User::findOrFail($employee->user_id)->createToken('agenda-test')->plainTextToken;
    }

    public function test_employee_can_create_list_edit_and_delete_their_own_agenda(): void
    {
        $employee = Employee::factory()->create();
        $this->withToken($this->token($employee))->withHeader('Idempotency-Key', 'agenda-create');
        $data = [
            'title' => 'Belajar',
            'agenda_date' => '2026-12-10',
            'start_time' => '19:00',
            'end_time' => '20:00',
            'notes' => 'Bawa catatan',
        ];

        $entry = $this->postJson('/api/v1/calendar/agenda', $data)
            ->assertCreated()->assertJsonPath('data.title', 'Belajar')->json('data.id');
        $this->postJson('/api/v1/calendar/agenda', $data)->assertCreated()->assertJsonPath('data.id', $entry);
        $this->assertDatabaseCount('employee_agenda_entries', 1);
        $this->assertDatabaseHas('employee_agenda_entries', ['id' => $entry, 'employee_id' => $employee->id]);
        $this->getJson('/api/v1/calendar/agenda?month=2026-12')->assertOk()->assertJsonPath('data.0.notes', 'Bawa catatan');
        $this->getJson('/api/v1/calendar/agenda?month=2027-01')->assertOk()->assertExactJson(['data' => []]);

        $this->putJson('/api/v1/calendar/agenda/'.$entry, ['title' => 'Belajar mandiri', 'agenda_date' => '2027-01-02'])->assertNoContent();
        $this->assertDatabaseHas('employee_agenda_entries', ['id' => $entry, 'title' => 'Belajar mandiri', 'start_time' => null, 'end_time' => null, 'notes' => null]);
        $this->deleteJson('/api/v1/calendar/agenda/'.$entry)->assertNoContent();
        $this->assertDatabaseMissing('employee_agenda_entries', ['id' => $entry]);
    }

    public function test_agenda_is_private_and_requires_login(): void
    {
        $owner = Employee::factory()->create();
        $other = Employee::factory()->create();
        $this->getJson('/api/v1/calendar/agenda?month=2026-12')->assertUnauthorized();
        $entry = $this->withToken($this->token($owner))->withHeader('Idempotency-Key', 'private-create')
            ->postJson('/api/v1/calendar/agenda', ['title' => 'Pribadi', 'agenda_date' => '2026-12-10'])
            ->assertCreated()->json('data.id');

        auth()->forgetGuards();
        $this->withToken($this->token($other));
        $this->getJson('/api/v1/calendar/agenda?month=2026-12')->assertOk()->assertExactJson(['data' => []]);
        $this->putJson('/api/v1/calendar/agenda/'.$entry, ['title' => 'Diubah', 'agenda_date' => '2026-12-11'])->assertNotFound();
        $this->deleteJson('/api/v1/calendar/agenda/'.$entry)->assertNotFound();
        $this->assertDatabaseHas('employee_agenda_entries', ['id' => $entry, 'employee_id' => $owner->id, 'title' => 'Pribadi']);
    }

    public function test_injected_owner_and_invalid_time_range_are_rejected(): void
    {
        $employee = Employee::factory()->create();
        $this->withToken($this->token($employee))->withHeader('Idempotency-Key', 'invalid-create');

        $this->postJson('/api/v1/calendar/agenda', [
            'employee_id' => Employee::factory()->create()->id,
            'title' => 'Agenda',
            'agenda_date' => '2026-12-10',
            'start_time' => '19:00',
            'end_time' => '18:30',
        ])->assertUnprocessable()->assertJsonValidationErrors(['employee_id', 'end_time']);

        $this->assertDatabaseCount('employee_agenda_entries', 0);
    }
}
