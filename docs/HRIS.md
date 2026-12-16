# HRIS: absensi sampai penggajian

Modul Absensi (`attendance`) kini mencakup jadwal, pengajuan & persetujuan,
cuti, lembur, dan koreksi absen. Reimbursement & Kasbon adalah modul berbayar
terpisah (`hr_claims`, butuh `attendance`). Penggajian (`payroll`, lihat
`docs/PAYROLL.md`) mengambil lembur, reimbursement, cicilan kasbon, dan THR
dari sini. Fitur mengacu pada sistem HRIS umum (mis. Mekari Talenta), dengan
nama dan tampilan Paketpas sendiri.

## Menu (Absensi)

| Menu | Halaman | Izin |
|---|---|---|
| Pengajuan Saya | `/app/self-service`: ajukan cuti/izin/sakit, lembur, koreksi absen, tukar shift, reimbursement, kasbon; saldo cuti, jadwal 7 hari, slip gaji (PDF), kotak persetujuan atasan | gerbang `self-service` (akun terhubung ke karyawan + `hr.self_service`) |
| Persetujuan HR | `/app/hr-requests`: Menunggu saya / Semua pengajuan, setujui massal, badge jumlah menunggu | `hr-requests.view` atau `hr-requests.approve` |
| Kehadiran | Harian, Rekap, Koreksi Absen (`/app/attendance-corrections`) | `attendance.view`, `corrections.*` |
| Jadwal Kerja | Jadwal Shift (`/app/schedules`), Pola Shift (`/app/shift-patterns`), Jam Kerja & Libur | `schedules.*`, `work-shifts.*` |
| Cuti & Lembur | Cuti/Izin/Sakit, Saldo Cuti (`/app/leave-balances`), Lembur (`/app/overtimes`), Jenis Cuti (`/app/leave-types`) | `leaves.*`, `overtimes.*` |
| Karyawan | Data Karyawan (atasan, status, kontrak, pola shift), Jabatan, Lokasi & Mesin | `employees.*` |
| Reimbursement & Kasbon | `/app/reimbursements` (+ jenis & batas), `/app/employee-loans` (+ jadwal cicilan) | `reimbursements.*`, `loans.*` |

## Jadwal

Shift satu karyawan pada satu tanggal ditentukan berurutan (`ScheduleResolver`):

1. Jadwal per tanggal (`work_schedules`, `work_shift_id` null = libur).
2. Pola shift berulang (`shift_patterns.cycle`, hari ke-1 = `employees.pattern_start_date`).
3. Jam kerja karyawan (`work_shift_id` + hari kerjanya).

Status absensi tetap dihitung saat dibuka; resolver memuat satu rentang
sekaligus (dua query) supaya rekap tidak melambat.

## Pengajuan & persetujuan berjenjang

Semua jenis memakai `hr_approvals` (morph alias `leave`, `overtime`,
`correction`, `shift_change`, `reimbursement`, `loan`). Alur per jenis diatur
di Pengaturan Modul › Pengajuan & Persetujuan (`hr.flow_<jenis>`):

- `auto` langsung disetujui;
- `supervisor` atasan langsung (`employees.supervisor_id` yang punya akun);
- `hr` pemegang `hr-requests.approve`;
- `supervisor_hr` atasan lalu HR.

Tanpa atasan, tingkat atasan dilewati ke HR. Yang dicatat admin dari halaman
admin langsung disetujui. Pengaju tidak bisa memutus pengajuannya sendiri
(kecuali super admin). Disetujui menjalankan efeknya (punch koreksi, jadwal
tukar shift, jadwal cicilan, saldo cuti pengganti lembur); dibatalkan setelah
disetujui mencabutnya. Kasbon yang cicilannya sudah dibayar/masuk gaji tidak
bisa dibatalkan.

## Cuti

- Jenis cuti (`leave_types`): kategori rekap (cuti/sakit/izin), memakai saldo,
  jatah per tahun, wajib lampiran, boleh ½ hari, maks hari, minimal H-n.
  Bawaan: Cuti Tahunan 12 hari, Cuti Pengganti (dari lembur), sakit, izin, dan
  cuti khusus UU 13/2003 (menikah, menikahkan anak, khitan/baptis anak, istri
  melahirkan/keguguran, keluarga meninggal, melahirkan).
- Saldo dihitung, tidak disimpan: hak (setelah `leave.eligible_months`, penuh
  di awal tahun atau bertambah per bulan) + sisa tahun lalu (maks
  `leave.carry_over_max`, hangus akhir bulan `leave.carry_over_expiry_month`)
  + penyesuaian − cuti bersama (hari libur bertanda cuti bersama, bila
  `leave.collective_deducts`) − cuti disetujui. Hari cuti disimpan saat diajukan
  (`days_taken`, hari kerja menurut jadwal).

## Lembur (PP 35/2021)

- `overtime.require_request`: hanya lembur yang diajukan & disetujui yang dibayar;
  mati = dihitung otomatis dari tap pulang setelah jam kerja.
- `overtime.cap_to_actual`: dibatasi jam tap sebenarnya. Minimal
  `overtime.min_minutes`, dibulatkan ke bawah `overtime.rounding`, maks
  `overtime.max_hours_per_day` jam pada hari kerja.
- Pengali: hari kerja jam ke-1 1,5×, berikutnya 2×; hari libur/istirahat 2× s/d
  7 jam (6 hari kerja/minggu) atau 8 jam (5 hari), jam berikutnya 3×, lalu 4×.
  Upah sejam = 1/173 upah sebulan.
- Kompensasi "Ganti cuti" menambah saldo Cuti Pengganti
  (jam ÷ `overtime.leave_hours_per_day`, kelipatan ½ hari) dan tidak dibayar.
- Payroll: `payroll.overtime_source` = `attendance` (bawaan) mengisi jam lembur
  slip dari sini; `manual` = isian manual di slip seperti sebelumnya.

## Reimbursement & Kasbon (modul `hr_claims`)

- Jenis reimbursement: batas per klaim dan per tahun, wajib nota, kena pajak.
  Dibayar "bersama gaji" (masuk slip sebagai pendapatan pada proses gaji yang
  mencakup tanggal nota) atau "langsung" (ditandai dibayar).
- Kasbon/pinjaman: cicilan rata (sisa pembulatan di cicilan terakhir), mulai
  bulan tertentu, dipotong di proses gaji yang periodenya sama atau sesudahnya,
  atau dibayar tunai. Lunas otomatis.
- Baris yang masuk proses gaji draft ditempel (`payroll_run_id`) supaya tidak
  terambil dua kali; menghapus proses gaji melepasnya; ditandai lunas saat proses
  gaji dibayar.
- Jurnal (bila modul Akuntansi aktif): kasbon cair D Piutang Karyawan 1-1250 /
  K Kas; cicilan tunai D Kas / K Piutang Karyawan; reimbursement langsung D Beban
  Reimbursement 6-1300 / K Kas. Lewat gaji: reimbursement ke Beban Reimbursement,
  cicilan mengkredit Piutang Karyawan.

## THR (PP 36/2021)

Opsi "Sertakan THR" saat membuat proses gaji, dengan tanggal hari raya. Masa
kerja ≥ 12 bulan = 1× upah, di bawahnya masa kerja/12 × upah. Upah =
`payroll.thr_basis`: gaji pokok + tunjangan tetap (bawaan) atau gaji pokok
saja; karyawan harian memakai rata-rata 12 bulan terakhir.

## Pengaturan (Pengaturan Modul)

`hr.*` (Pengajuan & Persetujuan): `self_service`, `payslip_self_service`,
`correction_max_days`, `flow_<jenis>`. `leave.*` dan `overtime.*` (Cuti &
Lembur): lihat di atas. Kunci payroll baru: `payroll.overtime_source`,
`payroll.thr_basis`.
