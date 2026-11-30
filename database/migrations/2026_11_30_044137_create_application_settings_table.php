<?php

use App\Services\ApplicationSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_settings', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->json('value');
            $table->timestamps();
        });
        DB::table('application_settings')->insert(['key' => 'application', 'value' => json_encode(ApplicationSettings::DEFAULTS, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        app(ApplicationSettings::class)->updateActiveTokenExpirations(60);
    }

    public function down(): void
    {
        Schema::dropIfExists('application_settings');
    }
};
