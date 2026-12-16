<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HRIS bagian 3: reimbursement, kasbon/pinjaman karyawan (modul hr_claims),
 * dan THR di proses gaji.
 *
 * Reimbursement yang dibayar lewat gaji dan cicilan kasbon ditempelkan ke
 * proses gaji draft saat dihitung (payroll_run_id), dilepas lagi bila proses
 * itu dihitung ulang tanpa mereka atau dihapus, dan dianggap lunas saat
 * proses gajinya ditandai dibayar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reimbursement_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->decimal('per_claim_limit', 15, 2)->nullable();
            $table->decimal('annual_limit', 15, 2)->nullable();
            $table->boolean('requires_receipt')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('reimbursements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reimbursement_type_id')->constrained()->restrictOnDelete();
            $table->date('expense_date');
            $table->decimal('amount', 15, 2);
            $table->decimal('approved_amount', 15, 2)->nullable();
            $table->string('description', 500);
            $table->string('receipt_path')->nullable();
            // payroll (ikut gaji) | direct (dibayar langsung)
            $table->string('payout', 8)->default('payroll');
            $table->foreignId('payroll_run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('current_level')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
            $table->index(['employee_id', 'expense_date']);
        });

        Schema::create('employee_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            // kasbon | pinjaman
            $table->string('kind', 10)->default('kasbon');
            $table->decimal('principal', 15, 2);
            $table->unsignedSmallInteger('installments');
            $table->decimal('installment_amount', 15, 2);
            // Bulan gaji cicilan pertama (YYYY-MM).
            $table->string('start_period', 7);
            $table->string('reason', 500);
            $table->date('disbursed_at')->nullable();
            // pending | approved (berjalan) | rejected | cancelled | paid_off
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('current_level')->default(0);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('employee_loan_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_loan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->string('period', 7);
            $table->decimal('amount', 15, 2);
            $table->foreignId('payroll_run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            // payroll | manual
            $table->string('paid_via', 8)->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['employee_loan_id', 'number']);
            $table->index(['tenant_id', 'period']);
        });

        Schema::table('payroll_runs', function (Blueprint $table) {
            // Tanggal hari raya bila THR dibayar bersama gaji periode ini.
            $table->date('thr_date')->nullable()->after('period_end');
        });

        Schema::table('payslips', function (Blueprint $table) {
            $table->decimal('thr_amount', 15, 2)->default(0)->after('net_pay');
            $table->unsignedSmallInteger('service_months')->nullable()->after('thr_amount');
            $table->decimal('overtime_pay_hours', 7, 2)->default(0)->after('overtime_holiday_hours');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropColumn(['thr_amount', 'service_months', 'overtime_pay_hours']);
        });
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropColumn('thr_date');
        });
        Schema::dropIfExists('employee_loan_installments');
        Schema::dropIfExists('employee_loans');
        Schema::dropIfExists('reimbursements');
        Schema::dropIfExists('reimbursement_types');
    }
};
