<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('initial_password')->default(false);
        });
        Schema::table('employee_requests', function (Blueprint $table) {
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('attachment_mime')->nullable();
            $table->unsignedInteger('attachment_size')->nullable();
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->constrained();
        });
        Schema::create('payslips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained();
            $table->string('period', 7);
            $table->json('earnings');
            $table->json('deductions');
            $table->decimal('gross_pay', 18, 2);
            $table->decimal('deduction_total', 18, 2);
            $table->decimal('net_pay', 18, 2);
            $table->string('pdf_path')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payslips');
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('employee_id');
        });
        Schema::table('employee_requests', function (Blueprint $table) {
            $table->dropColumn(['attachment_path', 'attachment_name', 'attachment_mime', 'attachment_size']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('initial_password');
        });
    }
};
