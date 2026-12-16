<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HRIS bagian 1: jadwal shift, atasan langsung, alur persetujuan berjenjang,
 * koreksi absen, dan tukar shift.
 *
 * Status kehadiran harian tetap dihitung saat dibuka (lihat
 * AttendanceCalculator); tabel di sini hanya menyimpan bahan hitungnya.
 *
 * Urutan sumber shift satu tanggal:
 *   1. work_schedules (jadwal per tanggal, termasuk hasil tukar shift)
 *   2. pola shift karyawan (shift_patterns, berulang tiap N hari)
 *   3. jam kerja karyawan (employees.work_shift_id + hari kerjanya)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_patterns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            // Daftar id jam kerja per hari dalam satu putaran; null = libur.
            $table->json('cycle');
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('shift_pattern_id')->nullable()->after('work_shift_id')->constrained()->nullOnDelete();
            $table->date('pattern_start_date')->nullable()->after('shift_pattern_id');
            $table->foreignId('supervisor_id')->nullable()->after('pattern_start_date')->constrained('employees')->nullOnDelete();
            // tetap | kontrak | harian | magang | percobaan
            $table->string('employment_status', 12)->nullable()->after('supervisor_id');
            $table->date('contract_end_date')->nullable()->after('employment_status');
        });

        Schema::create('work_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            // null = libur pada tanggal ini.
            $table->foreignId('work_shift_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 160)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'date']);
            $table->index(['tenant_id', 'date']);
        });

        Schema::table('holidays', function (Blueprint $table) {
            // Cuti bersama: libur, tetapi memotong saldo cuti tahunan bila diatur.
            $table->boolean('is_collective_leave')->default(false)->after('name');
        });

        // Satu baris per tingkat persetujuan satu pengajuan.
        Schema::create('hr_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('approvable_type', 40);
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedTinyInteger('level');
            // supervisor | hr
            $table->string('approver_kind', 12);
            // Untuk tingkat atasan: akun atasan saat diajukan.
            $table->foreignId('approver_user_id')->nullable()->constrained('users')->nullOnDelete();
            // waiting | pending | approved | rejected | skipped | cancelled
            $table->string('status', 10);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['approvable_type', 'approvable_id']);
            $table->index(['tenant_id', 'status', 'approver_kind']);
        });

        Schema::create('attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->time('check_in')->nullable();
            $table->time('check_out')->nullable();
            $table->string('reason', 500);
            $table->string('attachment_path')->nullable();
            $this->requestColumns($table);

            $table->index(['employee_id', 'date']);
        });

        Schema::table('attendance_punches', function (Blueprint $table) {
            // Tap buatan koreksi absen yang disetujui (source = correction).
            $table->foreignId('attendance_correction_id')->nullable()->after('selfie_path')->constrained()->cascadeOnDelete();
        });

        Schema::create('shift_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            // Shift lama (salinan saat diajukan) dan shift yang diminta; null = libur.
            $table->foreignId('from_shift_id')->nullable()->constrained('work_shifts')->nullOnDelete();
            $table->foreignId('to_shift_id')->nullable()->constrained('work_shifts')->nullOnDelete();
            $table->string('reason', 500);
            $this->requestColumns($table);

            $table->index(['employee_id', 'date']);
        });
    }

    /** Kolom bersama semua pengajuan karyawan (lihat App\Hr\HasApprovalFlow). */
    private function requestColumns(Blueprint $table): void
    {
        // pending | approved | rejected | cancelled
        $table->string('status', 10)->default('pending');
        $table->unsignedTinyInteger('current_level')->default(0);
        $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamp('decided_at')->nullable();
        $table->string('rejection_reason', 500)->nullable();
        $table->timestamps();
        $table->index(['tenant_id', 'status']);
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_change_requests');
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('attendance_correction_id');
        });
        Schema::dropIfExists('attendance_corrections');
        Schema::dropIfExists('hr_approvals');
        Schema::table('holidays', function (Blueprint $table) {
            $table->dropColumn('is_collective_leave');
        });
        Schema::dropIfExists('work_schedules');
        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supervisor_id');
            $table->dropConstrainedForeignId('shift_pattern_id');
            $table->dropColumn(['pattern_start_date', 'employment_status', 'contract_end_date']);
        });
        Schema::dropIfExists('shift_patterns');
    }
};
