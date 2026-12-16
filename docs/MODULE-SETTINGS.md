# Kontrak kerangka Pengaturan Modul & Hak Akses (Paketpas)

Tiga lapis pengaturan, dari atas ke bawah:

1. **Saklar modul pemilik SaaS** (`App\Billing\ModuleAccess`): modul apa yang dibeli klien.
2. **Pengaturan Modul** (halaman `/app/settings`): klien mengatur sendiri cara kerja modul yang terbuka untuknya.
3. **Hak akses**: per menu dan per aksi (izin `modul.aksi` di peran), per data sensitif (`fields.*`),
   dan pengecualian per pengguna (tambah/cabut izin di luar perannya).

## 1. ModuleAccess (saklar pemilik SaaS) — bentuk TIDAK berubah
- Tetap `App\Billing\ModuleAccess::MODULES` (label, description, abilities).
- BARU, opsional: `'requires' => ['attendance']`. Modul terbuka hanya bila semua modul yang dibutuhkan juga terbuka.
  Contoh: payroll requires attendance; production requires materials. Pakai kunci ini, jangan bikin cek sendiri.
- Izin tetap didaftarkan seperti sekarang: RolePermissionSeeder::$permissions + migrasi yang meng-insert slug baru.

## 2. Pengaturan per modul (diatur klien sendiri)
Satu kelas per modul, ditemukan otomatis (tanpa daftar pusat = tidak bentrok saat rebase):

```php
// app/Modules/Definitions/Payroll.php
namespace App\Modules\Definitions;

use App\Access\FieldGroup;
use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

class Payroll extends ModuleDefinition
{
    public function key(): string { return 'payroll'; }
    public function label(): string { return 'Penggajian'; }
    public function description(): string { return 'BPJS, PPh 21, dan komponen gaji.'; }
    public function order(): int { return 80; }               // urutan di halaman
    public function billingModule(): ?string { return ModuleAccess::PAYROLL; } // null = modul inti
    public function settingsAbility(): string { return 'payroll.settings'; }  // default 'settings.update'

    public function settings(): array
    {
        return [
            Setting::boolean('payroll.bpjs_kesehatan', 'Pakai BPJS Kesehatan')->default(true)->help('...'),
            Setting::decimal('payroll.bpjs_kes_company_rate', 'Tarif perusahaan')->default(4)
                ->min(0)->max(100)->suffix('%')->requires('payroll.bpjs_kesehatan'),
            Setting::integer('payroll.cutoff_day', 'Tanggal tutup buku')->default(25)->min(1)->max(31),
            Setting::select('payroll.pph21_method', 'Metode PPh 21', ['gross' => 'Gross', 'net' => 'Net'])->default('gross'),
            Setting::text('payroll.note', 'Catatan slip'),
        ];
    }

    public function sensitiveFields(): array
    {
        return [
            'salary' => FieldGroup::make('Gaji & potongan', ['basic_salary', 'net_pay'])
                ->description('Melihat gaji pokok, tunjangan, potongan, dan gaji bersih'),
        ];
    }
}
```

- Nilai disimpan di tabel `app_settings` (per tenant), kunci = nama lengkap setelan. Riwayat perubahan otomatis (`module_setting_changes`).
- Baca: `module_setting('payroll.bpjs_kesehatan')` -> sudah bertipe (bool/int/float/string), default bila belum diisi.
- Tulis dari kode (jarang): `app(App\Modules\ModuleSettings::class)->put(app(App\Modules\ModuleRegistry::class)->find('payroll'), ['payroll.x' => true], $user)`
  (tanda tangan: `put(ModuleDefinition $definition, array $input, ?User $actor = null): array`, mengembalikan kunci yang berubah).
- Di React: `const { setting } = useSession(); setting("payroll.x")` (nilai dari sesi, hanya modul yang terbuka).
- UI: halaman generik `/app/settings` (menu Pengaturan > Pengaturan Modul) merender semua modul yang aktif untuk klien.
  Tidak perlu halaman pengaturan sendiri. Modul yang dimatikan pemilik SaaS tidak tampil dan tidak bisa diubah.
- `requires('kunci.lain')`: setelan hanya tampil/berlaku bila setelan boolean itu menyala.

## 3. Hak akses per data sensitif (field)
- Tiap grup field punya izin `fields.<kode>` (mis. `fields.cost`, `fields.profit`, `fields.selling_price`, `fields.buyer`, `fields.salary`).
  Tambahkan slug-nya di RolePermissionSeeder (grup 'Data Sensitif') + migrasi izin Anda.
- Otomatis dibuang untuk yang tak berizin:
  - JSON Next.js (ViewDataSerializer) — kunci yang terdaftar di FieldGroup, di semua tingkat.
  - Excel: kolom TableExport boleh elemen ke-3 = kode grup: `['Gaji Pokok', 'sum', 'salary']`.
- Manual (PDF, API HP, kode lain): `App\Access\FieldAccess::allows($user, 'salary')`; untuk array: `FieldAccess::strip($user, $array)`.
- Di React selalu anggap kunci sensitif bisa TIDAK ADA. Cek izin di React: `can('fields.salary')`.
- `prices.view_cost` diganti `fields.profit` (+ `fields.cost` untuk HPP). Jangan pakai slug lama.

## 4. Izin yang butuh izin lain
`App\Access\PermissionDependencies::DEPENDS`: mis. `prices.view` butuh `fields.selling_price`. Gate menolak izin di kiri
bila prasyaratnya tidak ada (Super Admin selalu lolos). Modul baru boleh menambah baris.

## 5. Izin per pengguna
- Selain izin dari peran, tiap pengguna bisa diberi izin tambahan atau dicabut (tabel `permission_user`, kolom `allowed`).
- `$user->can('x.y')` sudah memperhitungkan ini; tidak ada yang perlu diubah di modul Anda.

- Diatur di halaman Ubah Pengguna (kartu "Hak Akses Khusus Pengguna Ini"), butuh `users.update` + `permissions.update`.
- Pengubah hanya bisa memberi atau mencabut izin yang ia miliki sendiri (`AccessGuard::unheldOverrides`).
  Super Admin tidak bisa dibatasi.

## 6. Tes
- `tests/Feature/Admin/ModuleSettingsTest.php`, `tests/Feature/Admin/FieldAccessTest.php`, `tests/Feature/Admin/UserPermissionOverrideTest.php`.
- Tes modul baru: daftarkan definisi palsu lewat `app(ModuleRegistry::class)->register(new class extends ModuleDefinition {...})`.

## 7. Setelan modul inti yang sudah ada
| Kunci | Arti | Bawaan |
|---|---|---|
| `orders.normal_ship_days` | Batas kirim pesanan (hari) | 2 |
| `orders.scan_allow_quantity` | QC Kemas boleh isi jumlah sekaligus | ya |
| `sales.require_sale_amount` | Penjualan manual wajib harga jual (bagi yang boleh melihat harga) | tidak |
| `inbounds.require_supplier` | Barang masuk wajib pemasok | tidak |
| `approvals.self_approve_<jenis>` | Pengaju berwenang langsung menyetujui (inbounds, outbounds manual, returns, adjustments, opnames, disposals); mati = wajib orang kedua | ya |
| `adjustments.require_note` | Penyesuaian stok wajib catatan | tidak |
| `opnames.require_all_counted` | Opname wajib semua barang dihitung | tidak |
| `returns.require_reason` | Retur wajib alasan (dokumen & stasiun) | tidak |
| `disposals.supplier_return_alert_days` | Retur pemasok dianggap terlambat (hari) | 14 |
| `attendance.*` | Selfie, luar radius, metode absen bawaan | — |
| `hr.*` | Pengajuan mandiri, slip gaji mandiri, batas hari koreksi, alur persetujuan per jenis (`hr.flow_<jenis>`) | lihat `docs/HRIS.md` |
| `leave.*`, `overtime.*` | Kebijakan saldo cuti dan aturan lembur | lihat `docs/HRIS.md` |
| `auto_restock.*`, `production_planning.*`, `daily_report.*`, `ship_sla.*` | Otomatisasi opsional, lihat docs/OTOMATISASI.md | mati |

Setelan teks boleh diberi aturan validasi tambahan: `Setting::text(...)->validateWith([EmailList::rule()])`.
