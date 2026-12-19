<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $calendar = json_decode(file_get_contents(database_path('seeders/data/national-collective-leave-verified.json')), true, flags: JSON_THROW_ON_ERROR);
        $now = now();
        foreach ($calendar as $year) {
            DB::table('holidays')->insertOrIgnore(array_map(fn (string $date): array => [
                'date' => $date, 'name' => 'Cuti bersama nasional', 'source' => 'national-collective-leave',
                'created_at' => $now, 'updated_at' => $now,
            ], $year['dates']));
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('holidays')->where('source', 'national-collective-leave')->delete();
    }
};
