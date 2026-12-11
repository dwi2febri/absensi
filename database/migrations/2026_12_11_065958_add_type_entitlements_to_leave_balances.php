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
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->unsignedBigInteger('leave_type_id')->default(1);
            $table->boolean('grant_overridden')->default(false);
            $table->unique(['employee_id', 'year', 'leave_type_id'], 'leave_balances_employee_year_type_unique');
        });
        Schema::table('leave_types', function (Blueprint $table) {
            $table->unsignedSmallInteger('default_days')->default(10);
        });
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropUnique(['employee_id', 'year']);
        });
        DB::table('leave_balances')->where('granted_days', '!=', 10)->update(['grant_overridden' => true]);
        DB::table('audit_logs')->where('action', 'leave.balance')->select('id', 'subject', 'changes')
            ->chunkById(250, function ($logs): void {
                foreach ($logs as $log) {
                    $year = json_decode($log->changes ?? '', true)['year'] ?? null;
                    if ($year && ctype_digit($log->subject)) {
                        DB::table('leave_balances')->where('employee_id', (int) $log->subject)
                            ->where('year', $year)->where('grant_overridden', false)->update(['grant_overridden' => true]);
                    }
                }
            });
        $this->adjustLegacyDebits(1);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('leave_balances')->where('leave_type_id', '!=', 1)->exists()) {
            throw new RuntimeException('Saldo per jenis cuti sudah digunakan. Pulihkan cadangan untuk kembali ke skema sebelumnya.');
        }

        $this->adjustLegacyDebits(-1);
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->unique(['employee_id', 'year']);
            $table->dropUnique('leave_balances_employee_year_type_unique');
            $table->dropColumn(['leave_type_id', 'grant_overridden']);
        });
        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropColumn('default_days');
        });
    }

    private function adjustLegacyDebits(int $direction): void
    {
        DB::table('leave_ledger')->join('employee_requests', 'employee_requests.id', '=', 'leave_ledger.employee_request_id')
            ->where('employee_requests.type', 'cuti')->where('employee_requests.details->leave_type_id', '>', 1)
            ->selectRaw('leave_balance_id AS id, -SUM(`change`) AS days')->groupBy('leave_balance_id')
            ->chunkById(250, function ($rows) use ($direction): void {
                foreach ($rows as $row) {
                    $balance = DB::table('leave_balances')->where('id', $row->id);
                    $balance->update(['days' => max(0, (int) $balance->value('days') + $direction * (int) $row->days)]);
                }
            }, 'leave_balance_id', 'id');
    }
};
