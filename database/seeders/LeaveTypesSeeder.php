<?php

namespace Database\Seeders;

use App\Services\AttendanceBreakdown;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LeaveTypesSeeder extends Seeder
{
    public function run(): void
    {
        $names = [
            'Dinas Luar Kota',
            'Izin Datang Terlambat',
            'Izin Pulang Cepat',
            'Sakit Dengan Surat Dokter',
            'Cuti tahunan',
            'Cuti Ibadah Umroh',
            'Cuti Menikah (special leave)',
            'Cuti Menikahkan Anak (special leave)',
            'Cuti Khitanan Anak (special leave)',
            'Cuti Baptis Anak (special leave)',
            'Cuti Istri Melahirkan atau Keguguran (special leave)',
            'Cuti Keluarga Meninggal (special leave)',
            'Cuti Anggota Keluarga Dalam Satu Rumah Meninggal (special leave)',
            'Cuti Ibadah Haji (special leave)',
            'Overtime Leave',
            'Cuti Melahirkan',
        ];

        $existingNames = DB::table('leave_types')->pluck('name')
            ->map(fn (string $name): string => mb_strtolower(trim($name)))
            ->flip();

        $timestamp = now();
        $newTypes = [];
        $usedCodes = DB::table('leave_types')->whereNotNull('breakdown_code')->pluck('breakdown_code')->flip();

        foreach ($names as $name) {
            if (! $existingNames->has(mb_strtolower($name))) {
                $code = AttendanceBreakdown::defaultRequestCode($name);
                $newTypes[] = [
                    'name' => $name,
                    'breakdown_code' => $code !== null && ! $usedCodes->has($code) ? $code : null,
                    'active' => true,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }
        }

        if ($newTypes !== []) {
            DB::table('leave_types')->insertOrIgnore($newTypes);
        }
    }
}
