# Penggajian (Payroll)

Modul opsional `payroll` (ModuleAccess), butuh modul `attendance`. Hak akses:
`payroll.view`, `payroll.manage`, `payroll.approve`, `payroll.settings`.

## Alur

1. **Profil Gaji** per karyawan (`/app/payroll-employees`): gaji pokok bulanan atau harian,
   status PTKP, NPWP/NIK, ikut BPJS atau tidak, kelas risiko JKK, rekening, komponen tetap.
2. **Komponen Gaji** (`/app/payroll-components`): tunjangan/potongan tetap, per hari hadir,
   atau persen gaji pokok; kena pajak atau tidak; berlaku untuk semua atau per karyawan.
3. **Proses Gaji** (`/app/payroll`): satu proses per bulan. Slip dihitung dari absensi
   periode itu (hari kerja dari shift, libur, cuti/izin, telat, lembur).
   Draft → Disetujui (dikunci, jurnal beban gaji bila modul akuntansi aktif) → Dibayar
   (jurnal pembayaran). Draft bisa dihitung ulang; yang disetujui bisa dibuka lagi selama
   belum dibayar dan belum ada proses berikutnya yang disetujui di tahun yang sama.
4. **Unduhan**: rekap Excel, file transfer bank, rekap iuran BPJS, rekap PPh 21, slip PDF.

## Aturan yang bisa diatur per perusahaan

Semua nilai di `App\Payroll\PayrollConfig::DEFAULTS`, disimpan sebagai pengaturan modul
(`payroll.*`). Setiap klien bebas memakai payroll **tanpa BPJS**, **tanpa PPh 21**, atau keduanya.

- BPJS Kesehatan 4% + 1% (batas upah Rp12 juta, +1% per anggota keluarga tambahan).
- BPJS Ketenagakerjaan per program: JHT 3,7% + 2%, JKK 0,24–1,74% sesuai kelas risiko,
  JKM 0,3%, JP 2% + 1% (batas upah Rp11.086.300 mulai 1 Maret 2026).
- Dasar upah BPJS: gaji pokok + tunjangan tetap, atau gaji pokok saja; upah minimum opsional.
- PPh 21: metode gross, gross-up (tunjangan pajak), atau ditanggung perusahaan. TER bulanan
  (PP 58/2023, kategori A/B/C) untuk Januari–November; Pasal 17 setahun di masa pajak terakhir
  (Desember atau karyawan keluar), dikurangi yang sudah dipotong; lebih bayar dikembalikan di slip.
  Biaya jabatan 5% maks Rp500rb/bulan; PTKP Rp54jt + Rp4,5jt kawin + Rp4,5jt per tanggungan (maks 3).
- PPh 21 DTP 2026 (PMK 105/2025, sektor padat karya, bruto ≤ Rp10jt/bulan) sebagai saklar.
- Potongan tidak hadir (prorata / nominal per hari / tidak), izin dipotong atau tidak,
  potongan telat (per menit / per kejadian / tidak), lembur (pembagi 173, 1,5x jam pertama, 2x berikutnya).
- Lembur, reimbursement, cicilan kasbon, dan THR dari modul HRIS: lihat `docs/HRIS.md`
  (`payroll.overtime_source`, `payroll.thr_basis`).
- Periode: kalender penuh atau tutup buku tanggal N.
- Tabel TER dan Pasal 17 bisa diubah per perusahaan (`/app/payroll-tax`) dan dikembalikan ke bawaan,
  supaya perubahan tarif pemerintah tidak menunggu rilis aplikasi.

## Jurnal

`App\Payroll\PayrollJournal` memakai `App\Accounting\JournalPoster` bila kelas itu ada dan modul
`accounting` aktif. Akun sistem: `salary_expense`, `bpjs_expense`, `salaries_payable`,
`bpjs_payable`, `pph21_payable`, `payroll_deductions_payable` (cadangan `salaries_payable`), `cash`.

## Catatan nilai

Slip menyimpan salinan profil (gaji pokok, PTKP, metode pajak) dan semua baris hitungan, sehingga
slip yang sudah disetujui tidak berubah walau aturan atau profil diganti kemudian.
