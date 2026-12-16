<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HRIS bagian 2: jenis cuti, saldo cuti, pengajuan cuti/izin berjenjang,
 * dan pengajuan lembur.
 *
 * Saldo cuti tidak disimpan sebagai angka berjalan. Ia dihitung dari hak
 * jenis cuti, penyesuaian (leave_balance_adjustments), dan hari cuti yang
 * disetujui (attendance_leaves.days_taken, dihitung sekali saat diajukan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            // cuti | sakit | izin: menentukan status di absensi & perlakuan gaji.
            $table->string('category', 10);
            $table->boolean('uses_balance')->default(false);
            $table->decimal('annual_quota', 5, 1)->default(0);
            $table->boolean('requires_attachment')->default(false);
            $table->boolean('allow_half_day')->default(true);
            $table->unsignedSmallInteger('max_days_per_request')->nullable();
            $table->unsignedSmallInteger('min_notice_days')->default(0);
            // annual (cuti tahunan) | compensation (cuti pengganti lembur) | null
            $table->string('system_key', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
        });

        Schema::table('attendance_leaves', function (Blueprint $table) {
            $table->foreignId('leave_type_id')->nullable()->after('type')->constrained()->nullOnDelete();
            // Hari kerja yang terpakai (tanpa libur & hari off), dihitung saat diajukan.
            $table->decimal('days_taken', 5, 1)->nullable()->after('is_half_day');
            // Catatan lama dari admin dianggap sudah disetujui.
            $table->string('status', 10)->default('approved')->after('created_by');
            $table->unsignedTinyInteger('current_level')->default(0)->after('status');
            $table->foreignId('requested_by')->nullable()->after('current_level')->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable()->after('requested_by');
            $table->string('rejection_reason', 500)->nullable()->after('decided_at');
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('leave_balance_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('days', 5, 1);
            // manual | opening | overtime
            $table->string('kind', 10)->default('manual');
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('overtime_request_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'leave_type_id', 'year']);
        });

        Schema::create('overtime_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            // Tanggal kerja (shift) tempat lembur menempel.
            $table->date('date');
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('planned_minutes');
            // Atasan/HR boleh menyetujui lebih pendek dari yang diajukan.
            $table->unsignedSmallInteger('approved_minutes')->nullable();
            // paid (dibayar) | leave (jadi cuti pengganti)
            $table->string('compensation', 6)->default('paid');
            $table->string('reason', 500);
            // pending | approved | rejected | cancelled
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('current_level')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'date']);
            $table->index(['tenant_id', 'status']);
        });

        // Catatan lama: isi jumlah hari kalender sebagai perkiraan.
        DB::table('attendance_leaves')->orderBy('id')->each(function (object $leave) {
            $days = $leave->is_half_day ? 0.5
                : (int) round((strtotime((string) $leave->end_date) - strtotime((string) $leave->start_date)) / 86400) + 1;
            DB::table('attendance_leaves')->where('id', $leave->id)->update(['days_taken' => $days]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_requests');
        Schema::dropIfExists('leave_balance_adjustments');
        Schema::table('attendance_leaves', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status']);
            $table->dropConstrainedForeignId('requested_by');
            $table->dropConstrainedForeignId('leave_type_id');
            $table->dropColumn(['days_taken', 'status', 'current_level', 'decided_at', 'rejection_reason']);
        });
        Schema::dropIfExists('leave_types');
    }
};
