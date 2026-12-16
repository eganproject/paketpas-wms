<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penggajian (modul payroll, butuh modul absensi).
 *
 * Saklar dan tarif (BPJS, PPh 21, potongan, lembur) disimpan sebagai
 * pengaturan modul di app_settings; tabel di sini hanya untuk data yang
 * berbentuk daftar.
 *
 * Slip gaji menyimpan salinan angka dan baris saat dihitung, jadi slip lama
 * tidak berubah ketika tarif, gaji pokok, atau komponen diubah kemudian.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Profil gaji per karyawan (1:1 dengan employees).
        Schema::create('employee_payrolls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('pay_basis', 10)->default('monthly'); // monthly | daily
            $table->decimal('base_salary', 15, 2)->default(0);
            $table->decimal('daily_wage', 15, 2)->default(0);
            $table->string('ptkp_status', 5)->default('TK/0');
            $table->string('tax_number', 30)->nullable();        // NPWP / NIK
            $table->string('tax_method', 10)->nullable();        // null = ikut pengaturan
            $table->boolean('is_taxable')->default(true);
            $table->boolean('bpjs_kesehatan')->default(true);
            $table->unsignedTinyInteger('bpjs_kes_extra_members')->default(0);
            $table->string('bpjs_kes_number', 30)->nullable();
            $table->boolean('bpjs_ketenagakerjaan')->default(true);
            $table->boolean('bpjs_pension')->default(true);
            $table->string('bpjs_tk_number', 30)->nullable();
            $table->string('bank_name', 60)->nullable();
            $table->string('bank_account_number', 40)->nullable();
            $table->string('bank_account_name', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Komponen gaji: tunjangan dan potongan berulang.
        Schema::create('payroll_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name', 80);
            $table->string('kind', 10);         // earning | deduction
            $table->string('calculation', 20);  // fixed | per_present_day | percent_of_base
            $table->decimal('default_amount', 15, 2)->default(0);
            $table->boolean('is_fixed')->default(false);   // tunjangan tetap (ikut dasar BPJS & lembur)
            $table->boolean('is_taxable')->default(true);
            $table->boolean('applies_to_all')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('employee_payroll_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_component_id')->constrained()->cascadeOnDelete();
            $table->decimal('component_amount', 15, 2);
            $table->timestamps();

            $table->unique(['employee_id', 'payroll_component_id'], 'employee_payroll_components_unique');
        });

        // Tabel TER & Pasal 17 milik klien (kosong = pakai bawaan).
        Schema::create('payroll_tax_brackets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('table_code', 10);   // ter_a | ter_b | ter_c | pasal17
            $table->decimal('upper_limit', 18, 2)->nullable(); // null = tak terbatas
            $table->decimal('rate', 7, 4);       // persen
            $table->timestamps();

            $table->index(['tenant_id', 'table_code']);
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->char('period', 7);           // YYYY-MM
            $table->date('period_start');
            $table->date('period_end');
            $table->date('pay_date')->nullable();
            $table->string('status', 10)->default('draft'); // draft | approved | paid
            $table->string('notes', 500)->nullable();
            $table->unsignedInteger('employees_count')->default(0);
            $table->decimal('total_earnings', 18, 2)->default(0);
            $table->decimal('total_deductions', 18, 2)->default(0);
            $table->decimal('total_net_pay', 18, 2)->default(0);
            $table->decimal('total_employer_contributions', 18, 2)->default(0);
            $table->decimal('total_pph21', 18, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'period']);
        });

        Schema::create('payslips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            // Salinan identitas & profil saat dihitung.
            $table->string('employee_code', 20);
            $table->string('employee_name', 120);
            $table->string('position', 80)->nullable();
            $table->string('pay_basis', 10);
            $table->string('ptkp_status', 5);
            $table->string('tax_method', 10);
            $table->char('ter_category', 1)->nullable();
            $table->decimal('ter_rate', 6, 2)->nullable();
            // Kehadiran.
            $table->unsignedSmallInteger('period_workdays')->default(0);
            $table->unsignedSmallInteger('employed_workdays')->default(0);
            $table->unsignedSmallInteger('present_days')->default(0);
            $table->unsignedSmallInteger('absent_days')->default(0);
            $table->unsignedSmallInteger('permission_days')->default(0);
            $table->unsignedSmallInteger('sick_days')->default(0);
            $table->unsignedSmallInteger('leave_days')->default(0);
            $table->unsignedSmallInteger('late_count')->default(0);
            $table->unsignedInteger('late_minutes')->default(0);
            // Isian manual.
            $table->unsignedSmallInteger('overtime_days')->default(0);
            $table->decimal('overtime_hours', 6, 2)->default(0);
            $table->decimal('overtime_holiday_hours', 6, 2)->default(0);
            $table->json('manual_lines')->nullable();
            $table->boolean('is_final_period')->default(false);
            $table->string('note', 500)->nullable();
            // Hasil.
            $table->decimal('base_salary', 15, 2)->default(0);
            $table->decimal('total_earnings', 15, 2)->default(0);
            $table->decimal('total_deductions', 15, 2)->default(0);
            $table->decimal('net_pay', 15, 2)->default(0);
            $table->decimal('employer_contributions', 15, 2)->default(0);
            $table->decimal('employer_bpjs', 15, 2)->default(0);
            $table->decimal('employee_bpjs', 15, 2)->default(0);
            $table->decimal('gross_pay', 15, 2)->default(0);   // bruto dasar PPh 21
            $table->decimal('pph21_amount', 15, 2)->default(0);
            $table->decimal('pph21_dtp', 15, 2)->default(0);
            $table->decimal('pension_deduction', 15, 2)->default(0); // JHT+JP karyawan
            // Rekening tujuan saat dihitung.
            $table->string('bank_name', 60)->nullable();
            $table->string('bank_account_number', 40)->nullable();
            $table->string('bank_account_name', 120)->nullable();
            $table->string('tax_number', 30)->nullable();
            $table->timestamps();

            $table->unique(['payroll_run_id', 'employee_id']);
            $table->index(['tenant_id', 'employee_id']);
        });

        Schema::create('payslip_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('payslip_id')->constrained()->cascadeOnDelete();
            $table->string('group', 10);    // earning | deduction | employer | info
            $table->string('code', 60);
            $table->string('label', 120);
            $table->decimal('line_amount', 18, 2);
            $table->decimal('quantity', 10, 2)->nullable();
            $table->boolean('is_taxable')->default(false);
            $table->string('note', 255)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payslip_lines');
        Schema::dropIfExists('payslips');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('payroll_tax_brackets');
        Schema::dropIfExists('employee_payroll_components');
        Schema::dropIfExists('payroll_components');
        Schema::dropIfExists('employee_payrolls');
    }
};
