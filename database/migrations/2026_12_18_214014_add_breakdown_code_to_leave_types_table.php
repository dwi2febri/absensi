<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('leave_types', function (Blueprint $table) {
            $table->string('breakdown_code', 12)->nullable()->unique();
        });
        foreach ([
            'Cuti tahunan' => 'CT', 'Cuti Menikah (special leave)' => 'CM',
            'Cuti Keluarga Meninggal (special leave)' => 'CKM', 'Cuti Melahirkan' => 'CL',
            'Cuti Istri Melahirkan atau Keguguran (special leave)' => 'CIM',
            'Dinas Luar Kota' => 'DLK', 'Sakit Dengan Surat Dokter' => 'SDS',
            'Izin Pulang Cepat' => 'IPC', 'Izin Datang Terlambat' => 'IDT',
        ] as $name => $code) {
            DB::table('leave_types')->where('name', $name)->update(['breakdown_code' => $code]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropUnique(['breakdown_code']);
            $table->dropColumn('breakdown_code');
        });
    }
};
