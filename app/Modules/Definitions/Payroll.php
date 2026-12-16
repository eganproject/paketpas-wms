<?php

namespace App\Modules\Definitions;

use App\Access\FieldGroup;
use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;
use App\Payroll\PayrollConfig as C;

/**
 * Pengaturan modul Penggajian yang diatur klien sendiri di halaman
 * Pengaturan Modul. Nilai bawaan dan sumber aturannya ada di
 * App\Payroll\PayrollConfig::DEFAULTS.
 */
class Payroll extends ModuleDefinition
{
    public function key(): string
    {
        return 'payroll';
    }

    public function label(): string
    {
        return 'Penggajian';
    }

    public function description(): string
    {
        return 'Periode gaji, BPJS Kesehatan & Ketenagakerjaan, PPh 21, potongan kehadiran, dan lembur.';
    }

    public function order(): int
    {
        return 80;
    }

    public function viewAbility(): string
    {
        return 'payroll.view';
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::PAYROLL;
    }

    public function settingsAbility(): string
    {
        return 'payroll.settings';
    }

    public function settings(): array
    {
        return [
            Setting::boolean('payroll.use_cutoff', 'Pakai tanggal tutup buku')->default(C::DEFAULTS['payroll.use_cutoff'])->help('Mati: absensi dihitung tanggal 1 sampai akhir bulan. Nyala: dari tanggal tutup buku +1 bulan lalu sampai tanggal tutup buku bulan ini.'),
            Setting::integer('payroll.cutoff_day', 'Tanggal tutup buku')->default(C::DEFAULTS['payroll.cutoff_day'])->min(1)->max(28)->requires('payroll.use_cutoff'),
            Setting::boolean('payroll.bpjs_kesehatan', 'Pakai BPJS Kesehatan')->default(C::DEFAULTS['payroll.bpjs_kesehatan'])->help('Matikan bila perusahaan belum mendaftarkan karyawan ke BPJS Kesehatan.'),
            Setting::decimal('payroll.bpjs_kes_company_rate', 'BPJS Kesehatan: tarif perusahaan')->default(C::DEFAULTS['payroll.bpjs_kes_company_rate'])->min(0)->max(100)->suffix('%')->requires('payroll.bpjs_kesehatan'),
            Setting::decimal('payroll.bpjs_kes_employee_rate', 'BPJS Kesehatan: tarif karyawan')->default(C::DEFAULTS['payroll.bpjs_kes_employee_rate'])->min(0)->max(100)->suffix('%')->requires('payroll.bpjs_kesehatan'),
            Setting::decimal('payroll.bpjs_kes_family_rate', 'BPJS Kesehatan: tarif per anggota keluarga tambahan')->default(C::DEFAULTS['payroll.bpjs_kes_family_rate'])->min(0)->max(100)->suffix('%')->help('Dipotong dari karyawan untuk anggota keluarga ke-6 dan seterusnya.')->requires('payroll.bpjs_kesehatan'),
            Setting::decimal('payroll.bpjs_kes_wage_cap', 'BPJS Kesehatan: batas upah tertinggi')->default(C::DEFAULTS['payroll.bpjs_kes_wage_cap'])->min(0)->suffix('Rp')->help('Perpres 64/2020: Rp12.000.000.')->requires('payroll.bpjs_kesehatan'),
            Setting::boolean('payroll.bpjs_ketenagakerjaan', 'Pakai BPJS Ketenagakerjaan')->default(C::DEFAULTS['payroll.bpjs_ketenagakerjaan'])->help('Saklar induk JHT, JKK, JKM, dan JP.'),
            Setting::boolean('payroll.jht', 'JHT (Jaminan Hari Tua)')->default(C::DEFAULTS['payroll.jht'])->requires('payroll.bpjs_ketenagakerjaan'),
            Setting::decimal('payroll.jht_company_rate', 'JHT: tarif perusahaan')->default(C::DEFAULTS['payroll.jht_company_rate'])->min(0)->max(100)->suffix('%')->requires('payroll.jht'),
            Setting::decimal('payroll.jht_employee_rate', 'JHT: tarif karyawan')->default(C::DEFAULTS['payroll.jht_employee_rate'])->min(0)->max(100)->suffix('%')->requires('payroll.jht'),
            Setting::boolean('payroll.jkk', 'JKK (Jaminan Kecelakaan Kerja)')->default(C::DEFAULTS['payroll.jkk'])->requires('payroll.bpjs_ketenagakerjaan'),
            Setting::decimal('payroll.jkk_rate', 'JKK: tarif (ditanggung perusahaan)')->default(C::DEFAULTS['payroll.jkk_rate'])->min(0)->max(100)->suffix('%')->help('Sesuai tingkat risiko: 0,24 sangat rendah; 0,54 rendah; 0,89 sedang; 1,27 tinggi; 1,74 sangat tinggi.')->requires('payroll.jkk'),
            Setting::boolean('payroll.jkm', 'JKM (Jaminan Kematian)')->default(C::DEFAULTS['payroll.jkm'])->requires('payroll.bpjs_ketenagakerjaan'),
            Setting::decimal('payroll.jkm_rate', 'JKM: tarif (ditanggung perusahaan)')->default(C::DEFAULTS['payroll.jkm_rate'])->min(0)->max(100)->suffix('%')->requires('payroll.jkm'),
            Setting::boolean('payroll.jp', 'JP (Jaminan Pensiun)')->default(C::DEFAULTS['payroll.jp'])->help('Wajib bagi perusahaan menengah dan besar.')->requires('payroll.bpjs_ketenagakerjaan'),
            Setting::decimal('payroll.jp_company_rate', 'JP: tarif perusahaan')->default(C::DEFAULTS['payroll.jp_company_rate'])->min(0)->max(100)->suffix('%')->requires('payroll.jp'),
            Setting::decimal('payroll.jp_employee_rate', 'JP: tarif karyawan')->default(C::DEFAULTS['payroll.jp_employee_rate'])->min(0)->max(100)->suffix('%')->requires('payroll.jp'),
            Setting::decimal('payroll.jp_wage_cap', 'JP: batas upah tertinggi')->default(C::DEFAULTS['payroll.jp_wage_cap'])->min(0)->suffix('Rp')->help('Naik tiap 1 Maret. 2026: Rp11.086.300.')->requires('payroll.jp'),
            Setting::select('payroll.bpjs_wage_basis', 'Dasar upah BPJS', C::BPJS_BASES)->default(C::DEFAULTS['payroll.bpjs_wage_basis']),
            Setting::decimal('payroll.bpjs_min_wage', 'Dasar upah BPJS paling rendah (UMK)')->default(C::DEFAULTS['payroll.bpjs_min_wage'])->min(0)->suffix('Rp')->help('Isi UMK setempat supaya iuran tidak dihitung di bawah UMK. 0 = tidak dipakai.'),
            Setting::boolean('payroll.pph21', 'Potong PPh 21')->default(C::DEFAULTS['payroll.pph21'])->help('Matikan bila PPh 21 tidak dihitung di Paketpas.'),
            Setting::select('payroll.pph21_method', 'Metode PPh 21', C::TAX_METHODS)->default(C::DEFAULTS['payroll.pph21_method'])->help('Bisa diganti per karyawan di Profil Gaji.')->requires('payroll.pph21'),
            Setting::decimal('payroll.position_cost_rate', 'Biaya jabatan')->default(C::DEFAULTS['payroll.position_cost_rate'])->min(0)->max(100)->suffix('%')->help('Dipakai di masa pajak terakhir (Desember).')->requires('payroll.pph21'),
            Setting::decimal('payroll.position_cost_monthly_cap', 'Biaya jabatan maksimal per bulan')->default(C::DEFAULTS['payroll.position_cost_monthly_cap'])->min(0)->suffix('Rp')->help('Rp500.000 (Rp6.000.000 setahun).')->requires('payroll.pph21'),
            Setting::decimal('payroll.ptkp_base', 'PTKP wajib pajak')->default(C::DEFAULTS['payroll.ptkp_base'])->min(0)->suffix('Rp')->help('PMK 101/2016: Rp54.000.000 setahun.')->requires('payroll.pph21'),
            Setting::decimal('payroll.ptkp_married', 'PTKP tambahan kawin')->default(C::DEFAULTS['payroll.ptkp_married'])->min(0)->suffix('Rp')->requires('payroll.pph21'),
            Setting::decimal('payroll.ptkp_dependent', 'PTKP per tanggungan')->default(C::DEFAULTS['payroll.ptkp_dependent'])->min(0)->suffix('Rp')->requires('payroll.pph21'),
            Setting::integer('payroll.ptkp_max_dependents', 'Tanggungan maksimal')->default(C::DEFAULTS['payroll.ptkp_max_dependents'])->min(0)->max(10)->requires('payroll.pph21'),
            Setting::boolean('payroll.pph21_dtp', 'PPh 21 ditanggung pemerintah (DTP)')->default(C::DEFAULTS['payroll.pph21_dtp'])->help('PMK 105/2025, tahun 2026: hanya industri alas kaki, tekstil & pakaian jadi, furnitur, kulit & barang dari kulit, serta pariwisata. Pajak dipotong lalu dibayar tunai ke karyawan.')->requires('payroll.pph21'),
            Setting::decimal('payroll.pph21_dtp_max_gross', 'DTP: bruto maksimal per bulan')->default(C::DEFAULTS['payroll.pph21_dtp_max_gross'])->min(0)->suffix('Rp')->requires('payroll.pph21_dtp'),
            Setting::select('payroll.absence_deduction', 'Potongan tidak hadir', C::ABSENCE_MODES)->default(C::DEFAULTS['payroll.absence_deduction'])->help('Hanya untuk karyawan bergaji bulanan. Karyawan harian hanya dibayar hari hadir.'),
            Setting::decimal('payroll.absence_deduction_amount', 'Potongan per hari tidak hadir (nominal tetap)')->default(C::DEFAULTS['payroll.absence_deduction_amount'])->min(0)->suffix('Rp')->help('Dipakai bila potongan tidak hadir = nominal tetap.'),
            Setting::boolean('payroll.deduct_permission_leave', 'Izin ikut dipotong')->default(C::DEFAULTS['payroll.deduct_permission_leave'])->help('Sakit dan cuti tidak pernah dipotong.'),
            Setting::select('payroll.late_deduction', 'Potongan telat', C::LATE_MODES)->default(C::DEFAULTS['payroll.late_deduction']),
            Setting::decimal('payroll.late_deduction_amount', 'Nominal potongan telat')->default(C::DEFAULTS['payroll.late_deduction_amount'])->min(0)->suffix('Rp')->help('Per menit atau per kali, sesuai pilihan di atas.'),
            Setting::boolean('payroll.overtime', 'Hitung lembur')->default(C::DEFAULTS['payroll.overtime']),
            Setting::select('payroll.overtime_source', 'Sumber jam lembur', C::OVERTIME_SOURCES)->default(C::DEFAULTS['payroll.overtime_source'])->help('Otomatis: lembur yang disetujui (dan dibatasi tap absen bila diatur di Cuti & Lembur) dihitung per hari dengan pengali PP 35/2021. Manual: jam lembur diisi per slip.')->requires('payroll.overtime'),
            Setting::integer('payroll.overtime_divisor', 'Pembagi upah sejam')->default(C::DEFAULTS['payroll.overtime_divisor'])->min(1)->max(400)->requires('payroll.overtime'),
            Setting::decimal('payroll.overtime_first_hour_rate', 'Lembur hari kerja: jam pertama')->default(C::DEFAULTS['payroll.overtime_first_hour_rate'])->min(0)->max(10)->suffix('x')->requires('payroll.overtime'),
            Setting::decimal('payroll.overtime_next_hour_rate', 'Lembur hari kerja: jam berikutnya')->default(C::DEFAULTS['payroll.overtime_next_hour_rate'])->min(0)->max(10)->suffix('x')->requires('payroll.overtime'),
            Setting::decimal('payroll.overtime_holiday_rate', 'Lembur hari libur')->default(C::DEFAULTS['payroll.overtime_holiday_rate'])->min(0)->max(10)->suffix('x')->help('Jam pertama sampai ke-7 (6 hari kerja) atau ke-8 (5 hari kerja). Jam berikutnya +1x, lalu +2x, sesuai PP 35/2021.')->requires('payroll.overtime'),
            Setting::select('payroll.thr_basis', 'Dasar upah THR', C::THR_BASES)->default(C::DEFAULTS['payroll.thr_basis'])->help('PP 36/2021: upah sebulan = gaji pokok + tunjangan tetap. THR dibayar dengan memilih tanggal hari raya saat membuat proses gaji.'),
            Setting::text('payroll.slip_note', 'Catatan di slip gaji')->default(C::DEFAULTS['payroll.slip_note'])->help('Mis. "Slip ini sah tanpa tanda tangan."'),
        ];
    }

    public function sensitiveFields(): array
    {
        return [
            'salary' => FieldGroup::make('Gaji & potongan', C::SALARY_FIELDS)
                ->description('Melihat gaji pokok, tunjangan, potongan, dan gaji bersih karyawan'),
        ];
    }
}
