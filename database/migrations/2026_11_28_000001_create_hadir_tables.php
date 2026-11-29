<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('role')->default('pegawai')->index();
            $t->boolean('active')->default(true);
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->string('code', 3)->unique();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('offices', function (Blueprint $t) {
            $t->id();
            $t->string('code', 6)->unique();
            $t->foreignId('branch_id')->nullable()->constrained();
            $t->string('name');
            $t->string('type', 2);
            $t->text('address')->nullable();
            $t->boolean('active')->default(true);
            $t->json('source_data')->nullable();
            $t->timestamps();
        });
        Schema::create('user_offices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('office_id')->constrained();
            $t->unique(['user_id', 'office_id']);
        });
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->unique()->constrained();
            $t->string('simpeg_id')->unique();
            $t->string('nip')->unique();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('position')->nullable();
            $t->foreignId('office_id')->nullable()->constrained();
            $t->boolean('active')->default(true);
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
        });
        Schema::create('employee_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('office_id')->constrained();
            $t->date('valid_from');
            $t->date('valid_until')->nullable();
            $t->timestamps();
        });
        Schema::create('attendance_locations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('office_id')->constrained();
            $t->string('name');
            $t->decimal('latitude', 10, 7);
            $t->decimal('longitude', 10, 7);
            $t->unsignedInteger('radius_m');
            $t->string('timezone')->default('Asia/Jakarta');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('employee_attendance_locations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('attendance_location_id')->constrained();
            $t->date('valid_from');
            $t->date('valid_until')->nullable();
            $t->boolean('allow_check_in')->default(true);
            $t->boolean('allow_check_out')->default(true);
            $t->boolean('is_primary')->default(false);
            $t->foreignId('assigned_by')->constrained('users');
            $t->text('assignment_reason');
            $t->timestamps();
            $t->index(['employee_id', 'attendance_location_id', 'valid_from'], 'eal_employee_location_date_idx');
        });
        Schema::create('shifts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->time('start_time');
            $t->time('end_time');
            $t->unsignedInteger('grace_minutes')->default(0);
            $t->timestamps();
        });
        Schema::create('work_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('shift_id')->constrained();
            $t->date('work_date');
            $t->unique(['employee_id', 'work_date']);
            $t->timestamps();
        });
        Schema::create('holidays', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('employee_devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->string('device_id');
            $t->string('name');
            $t->string('platform');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['employee_id', 'device_id']);
        });
        Schema::create('face_enrollments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained()->unique();
            $t->string('provider_reference');
            $t->foreignId('enrolled_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('attendance_challenges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('employee_id')->constrained();
            $t->string('device_id');
            $t->unsignedBigInteger('token_id');
            $t->string('action');
            $t->string('nonce');
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
        });
        Schema::create('attendance_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->date('work_date');
            $t->string('status');
            $t->timestamp('check_in_at');
            $t->timestamp('check_out_at')->nullable();
            $t->unsignedInteger('late_minutes')->default(0);
            $t->unsignedInteger('early_minutes')->default(0);
            $t->json('schedule_snapshot');
            $t->json('employee_snapshot');
            $t->timestamps();
            $t->unique(['employee_id', 'work_date']);
        });
        Schema::create('attendance_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attendance_session_id')->constrained();
            $t->foreignId('attendance_location_id')->constrained();
            $t->string('action');
            $t->timestamp('server_time');
            $t->json('location_snapshot');
            $t->decimal('latitude', 10, 7);
            $t->decimal('longitude', 10, 7);
            $t->decimal('accuracy_m', 8, 2);
            $t->decimal('distance_m', 10, 2);
            $t->json('face_result');
            $t->string('device_id');
            $t->unique(['attendance_session_id', 'action']);
            $t->timestamps();
        });
        Schema::create('face_verification_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->string('challenge_id');
            $t->string('outcome');
            $t->timestamps();
        });
        Schema::create('leave_balances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->unsignedInteger('year');
            $t->unsignedInteger('days')->default(0);
            $t->unique(['employee_id', 'year']);
            $t->timestamps();
        });
        Schema::create('employee_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('office_id')->constrained();
            $t->foreignId('approver_id')->constrained('users');
            $t->string('type');
            $t->string('status')->default('submitted')->index();
            $t->date('start_date');
            $t->date('end_date');
            $t->text('reason');
            $t->unsignedInteger('duration')->default(0);
            $t->decimal('amount', 15, 2)->nullable();
            $t->json('details')->nullable();
            $t->timestamps();
        });
        Schema::create('approval_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_request_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->string('decision');
            $t->text('note')->nullable();
            $t->timestamps();
        });
        Schema::create('leave_ledger', function (Blueprint $t) {
            $t->id();
            $t->foreignId('leave_balance_id')->constrained();
            $t->foreignId('employee_request_id')->unique()->constrained();
            $t->integer('change');
            $t->timestamps();
        });
        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('path');
            $t->string('original_name');
            $t->foreignId('office_id')->nullable()->constrained();
            $t->foreignId('uploaded_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('announcements', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->text('body');
            $t->foreignId('office_id')->nullable()->constrained();
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('title');
            $t->text('body');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->string('action');
            $t->string('subject');
            $t->json('changes')->nullable();
            $t->timestamps();
        });
        Schema::create('idempotency_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('key', 100);
            $t->string('operation');
            $t->string('fingerprint', 64);
            $t->json('response')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'key', 'operation']);
        });
    }

    public function down(): void
    {
        foreach (['idempotency_records', 'audit_logs', 'notifications', 'announcements', 'documents', 'leave_ledger', 'approval_actions', 'employee_requests', 'leave_balances', 'face_verification_attempts', 'attendance_events', 'attendance_sessions', 'attendance_challenges', 'face_enrollments', 'employee_devices', 'holidays', 'work_schedules', 'shifts', 'employee_attendance_locations', 'attendance_locations', 'employee_assignments', 'employees', 'user_offices', 'offices', 'branches'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role', 'active']));
    }
};
