<?php

namespace App\Console\Commands;

use App\Models\AttendanceLocation;
use App\Models\Office;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ImportOfficeCoordinates extends Command
{
    protected $signature = 'offices:import-coordinates {--apply : Simpan titik yang belum tersedia}';

    protected $description = 'Impor koordinat kantor dari daftar yang dicocokkan berdasarkan kode dan nama';

    public function handle(): int
    {
        $rows = json_decode(file_get_contents(database_path('seeders/data/office-coordinates.json')), true, flags: JSON_THROW_ON_ERROR);
        Validator::make(['rows' => $rows], [
            'rows' => 'required|array|min:1', 'rows.*.code' => 'required|digits:6|distinct',
            'rows.*.latitude' => 'required|numeric|between:-90,90',
            'rows.*.longitude' => 'required|numeric|between:-180,180',
            'rows.*.requires_review' => 'required|boolean', 'rows.*.operational' => 'required|boolean',
            'rows.*.source_note' => 'required|string',
        ])->validate();
        $offices = Office::whereIn('code', array_column($rows, 'code'))->get()->keyBy('code');
        foreach ($rows as $row) {
            if (! isset($offices[$row['code']]) || $offices[$row['code']]->name !== $row['name']) {
                $this->error('Kode/nama kantor tidak cocok: '.$row['code'].' '.$row['name']);

                return self::FAILURE;
            }
        }
        if (! $this->option('apply')) {
            $this->info(count($rows).' kantor cocok. Jalankan dengan --apply untuk menyimpan. Titik yang sudah ada dipertahankan.');

            return self::SUCCESS;
        }
        $created = DB::transaction(function () use ($rows, $offices): int {
            $created = 0;
            foreach ($rows as $row) {
                $office = Office::whereKey($offices[$row['code']]->id)->lockForUpdate()->firstOrFail();
                if (AttendanceLocation::where('office_id', $office->id)->exists()) {
                    continue;
                }
                AttendanceLocation::create([
                    'office_id' => $office->id, 'name' => 'Titik absensi '.$office->name,
                    'latitude' => $row['latitude'], 'longitude' => $row['longitude'], 'radius_m' => 100,
                    'timezone' => 'Asia/Jakarta',
                    'active' => $office->active && $row['operational'] && ! $row['requires_review'],
                    'requires_review' => $row['requires_review'], 'source_note' => $row['source_note'],
                ]);
                $created++;
            }
            DB::table('audit_logs')->insert([
                'user_id' => null, 'action' => 'office.coordinates.import', 'subject' => 'source-list',
                'changes' => json_encode(['created' => $created, 'source' => 'office-coordinates.json']),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $created;
        });
        $this->info($created.' titik disimpan; '.(count($rows) - $created).' kantor dengan titik yang sudah ada dipertahankan.');

        return self::SUCCESS;
    }
}
