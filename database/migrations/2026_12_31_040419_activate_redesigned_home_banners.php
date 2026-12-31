<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BACKUP_KEY = 'home_banners_before_349x63_v4';

    public function up(): void
    {
        DB::transaction(function (): void {
            $previous = DB::table('application_settings')->where('key', 'home_banners')->lockForUpdate()->first();
            if (! $previous || DB::table('application_settings')->where('key', self::BACKUP_KEY)->exists()) {
                return;
            }

            DB::table('application_settings')->insert([
                'key' => self::BACKUP_KEY, 'value' => $previous->value, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('application_settings')->where('key', 'home_banners')->update([
                'value' => json_encode(['enabled' => true, 'items' => [
                    ['id' => 'integritas', 'title' => 'Integritas dimulai dari diri sendiri', 'active' => true],
                    ['id' => 'keamanan-akun', 'title' => 'Jaga akun, lindungi data', 'active' => true],
                    ['id' => 'laporkan-kecurangan', 'title' => 'Lihat kecurangan? Berani laporkan!', 'active' => true],
                ]], JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $backup = DB::table('application_settings')->where('key', self::BACKUP_KEY)->lockForUpdate()->first();
            if (! $backup) {
                return;
            }
            DB::table('application_settings')->updateOrInsert(['key' => 'home_banners'], ['value' => $backup->value, 'updated_at' => now()]);
            DB::table('application_settings')->where('key', self::BACKUP_KEY)->delete();
        });
    }
};
