<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Office;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OfficeSeeder extends Seeder
{
    public function run(): void
    {
        $rows = json_decode(file_get_contents(database_path('imports/offices.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                if ($row['type'] === 'KC') {
                    Branch::updateOrCreate(['code' => $row['branch_code']], ['name' => $row['name']]);
                }
            }
            foreach ($rows as $row) {
                Office::firstOrCreate(['code' => $row['code']], ['branch_id' => Branch::where('code', $row['branch_code'])->value('id'), 'name' => $row['name'], 'type' => $row['type'], 'address' => $row['address'], 'active' => ! str_contains(strtolower($row['name']), '(off)'), 'source_data' => $row]);
            }
        });
    }
}
