<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_tokens', function (Blueprint $table) {
            $table->string('provider', 16)->default('apns');
        });
    }

    public function down(): void
    {
        Schema::table('push_tokens', fn (Blueprint $table) => $table->dropColumn('provider'));
    }
};
