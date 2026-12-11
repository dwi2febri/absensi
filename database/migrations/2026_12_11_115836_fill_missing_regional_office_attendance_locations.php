<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, array{string, float, float, int}> */
    private const LOCATIONS = [
        '000001' => ['Titik absensi Kantor Wilayah Semarang', -6.9003900, 110.6285000, 100],
        '000002' => ['Titik absensi Kantor Wilayah Solo Raya', -7.6471590, 110.8339467, 100],
        '000003' => ['Titik absensi Kantor Wilayah Banyumas', -7.3970920, 109.6965770, 99],
        '000004' => ['Titik absensi Kantor Wilayah Pekalongan', -6.9761820, 109.1274390, 100],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $offices = DB::table('offices')->whereNull('deleted_at')
                ->whereIn('code', array_keys(self::LOCATIONS))
                ->orderBy('id')->lockForUpdate()->get(['id', 'code', 'active']);
            $created = [];
            foreach ($offices as $office) {
                $existing = DB::table('attendance_locations')->where('office_id', $office->id)
                    ->where('assignment_only', false)->lockForUpdate()->first(['id']);
                if ($existing !== null) {
                    continue;
                }

                [$name, $latitude, $longitude, $radius] = self::LOCATIONS[$office->code];
                $created[$office->code] = DB::table('attendance_locations')->insertGetId([
                    'office_id' => $office->id,
                    'name' => $name,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'radius_m' => $radius,
                    'timezone' => 'Asia/Jakarta',
                    'active' => (bool) $office->active,
                    'requires_review' => false,
                    'assignment_only' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($created !== []) {
                DB::table('audit_logs')->insert([
                    'user_id' => null,
                    'action' => 'office.coordinates.fill_regional_locations',
                    'subject' => 'cabang-dan-kantor (1).xlsx',
                    'changes' => json_encode(['created' => $created], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Titik absensi yang ditambahkan dapat terhubung ke riwayat kehadiran.');
    }
};
