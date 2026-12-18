<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Klaim Retur & Barang Hilang. Lihat docs/KLAIM.md. */
class Claims extends ModuleDefinition
{
    public function key(): string
    {
        return 'claims';
    }

    public function label(): string
    {
        return 'Klaim Retur & Barang Hilang';
    }

    public function description(): string
    {
        return 'Kapan retur dan paket dianggap perlu diklaim, dan batas waktu pengajuan klaim.';
    }

    public function order(): int
    {
        return 39;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::CLAIMS;
    }

    public function settings(): array
    {
        return [
            Setting::integer('claims.return_overdue_days', 'Retur dianggap tidak kembali setelah')
                ->default(14)->min(3)->max(90)->suffix('hari sejak pengajuan retur')
                ->help('Retur marketplace yang barangnya harus kembali tetapi belum diterima gudang selama ini muncul di "Perlu Diklaim".'),
            Setting::integer('claims.transit_overdue_days', 'Paket dianggap tertahan di kurir setelah')
                ->default(7)->min(2)->max(60)->suffix('hari sejak dikirim')
                ->help('Pesanan yang masih berstatus dikirim (belum sampai) selama ini muncul di "Perlu Diklaim".'),
            Setting::integer('claims.deadline_days', 'Batas pengajuan klaim')
                ->default(7)->min(1)->max(90)->suffix('hari sejak kejadian')
                ->help('Dipakai sebagai batas bawaan saat klaim dibuat. Sesuaikan dengan aturan marketplace/kurir; bisa diubah per klaim.'),
        ];
    }
}
