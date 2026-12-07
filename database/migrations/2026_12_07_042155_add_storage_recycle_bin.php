<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_event_photos', function (Blueprint $table): void {
            $table->timestamp('deleted_at')->nullable()->index();
        });
        Schema::create('recycled_records', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 30);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('office_id');
            $table->string('title');
            $table->longText('payload');
            $table->timestamp('deleted_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recycled_records');
        Schema::table('attendance_event_photos', function (Blueprint $table): void {
            $table->dropColumn('deleted_at');
        });
    }
};
