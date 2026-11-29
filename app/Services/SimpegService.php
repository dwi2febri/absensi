<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class SimpegService
{
    public function sync(): int
    {
        return Cache::lock('hadir:simpeg-sync', 180)->block(3, fn () => $this->synchronize());
    }

    private function synchronize(): int
    {
        if (config('hadir.simpeg_driver') === 'mysql') {
            $response = ['data' => app(ReadOnlySimpegSource::class)->fetch()];
        } elseif (config('hadir.simpeg_driver') === 'http') {
            if (! config('hadir.simpeg_url') || ! config('hadir.simpeg_token')) {
                throw new \RuntimeException('Isi SIMPEG_URL dan SIMPEG_TOKEN.');
            }
            $response = Http::withToken(config('hadir.simpeg_token'))->acceptJson()->timeout(30)->get(config('hadir.simpeg_url'))->throw()->json();
        } else {
            throw new \RuntimeException('SIMPEG_DRIVER harus http atau mysql.');
        }
        $data = Validator::make($response ?? [], [
            'data' => 'required|array|min:1', 'data.*.id' => 'required|string|max:100|distinct', 'data.*.nip' => 'required|string|max:100|distinct',
            'data.*.nama' => 'required|string|max:255', 'data.*.email' => 'nullable|email', 'data.*.jabatan' => 'nullable|string|max:255',
            'data.*.kode_kantor_detail' => 'required|string|exists:offices,code', 'data.*.aktif' => 'required|boolean',
            'data.*.work_unit' => 'nullable|string|max:255', 'data.*.job_level' => 'nullable|string|max:255', 'data.*.job_group' => 'nullable|string|max:255',
        ])->validate()['data'];

        return DB::transaction(function () use ($data) {
            foreach ($data as $row) {
                $office = Office::where('code', $row['kode_kantor_detail'])->firstOrFail();
                $employee = Employee::where('simpeg_id', $row['id'])->lockForUpdate()->first();
                $oldOffice = $employee?->office_id;
                $employee = Employee::updateOrCreate(['simpeg_id' => $row['id']], ['nip' => $row['nip'], 'name' => $row['nama'], 'email' => $row['email'] ?? null, 'position' => $row['jabatan'] ?? null, 'work_unit' => $row['work_unit'] ?? null, 'job_level' => $row['job_level'] ?? null, 'job_group' => $row['job_group'] ?? null, 'office_id' => $office->id, 'active' => $row['aktif'], 'synced_at' => now()]);
                if ($oldOffice !== $office->id) {
                    DB::table('employee_assignments')->where('employee_id', $employee->id)->whereNull('valid_until')->update(['valid_until' => today('Asia/Jakarta')->toDateString(), 'updated_at' => now()]);
                    DB::table('employee_assignments')->insert(['employee_id' => $employee->id, 'office_id' => $office->id, 'valid_from' => today('Asia/Jakarta')->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
                }
                if ($employee->active && ! $employee->user_id) {
                    app(EmployeeAccountService::class)->provision($employee);
                    $employee->refresh();
                }
                if (! $row['aktif'] && $employee->user_id) {
                    DB::table('users')->where('id', $employee->user_id)->update(['active' => false]);
                    DB::table('personal_access_tokens')->where('tokenable_id', $employee->user_id)->where('tokenable_type', User::class)->delete();
                    DB::table('sessions')->where('user_id', $employee->user_id)->delete();
                }
            }

            app(AnnualLeaveService::class)->initializeYear((int) now('Asia/Jakarta')->format('Y'), Employee::whereIn('simpeg_id', array_column($data, 'id'))->pluck('id')->all());

            return count($data);
        });
    }
}
