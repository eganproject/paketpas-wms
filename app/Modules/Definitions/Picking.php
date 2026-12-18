<?php

namespace App\Modules\Definitions;

use App\Billing\ModuleAccess;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Picking gelombang (batch picking). Lihat docs/PICKING-GELOMBANG.md. */
class Picking extends ModuleDefinition
{
    public const MAX_ORDERS = 'picking.max_orders';

    public const REQUIRE_LOCATION_SCAN = 'picking.require_location_scan';

    public const SORTED_COUNTS_AS_SCANNED = 'picking.sorted_counts_as_scanned';

    public function key(): string
    {
        return 'picking';
    }

    public function label(): string
    {
        return 'Picking Gelombang';
    }

    public function description(): string
    {
        return 'Ambil barang untuk banyak pesanan sekali jalan, lalu sortir ke slot per pesanan sebelum QC Kemas.';
    }

    public function order(): int
    {
        return 47;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::BATCH_PICKING;
    }

    public function settings(): array
    {
        return [
            Setting::integer(self::MAX_ORDERS, 'Pesanan per gelombang paling banyak')
                ->default(30)->min(2)->max(200)->suffix('pesanan')
                ->help('Gelombang yang terlalu besar membuat meja sortir penuh. 20 sampai 40 pesanan biasanya pas untuk satu troli.'),
            Setting::boolean(self::REQUIRE_LOCATION_SCAN, 'Wajib scan lokasi rak sebelum ambil')
                ->default(false)
                ->help('Picker harus scan label QR lokasi dulu, baru barangnya. Mencegah ambil dari rak yang salah. Hanya berlaku bila modul Lokasi Rak aktif.'),
            Setting::boolean(self::SORTED_COUNTS_AS_SCANNED, 'Barang hasil sortir langsung tercentang di QC Kemas')
                ->default(false)
                ->help('Bila menyala, resi yang sudah lengkap disortir cukup discan resinya di QC Kemas, barangnya dianggap sudah discan. Bila mati, packer tetap scan ulang setiap barang (paling aman).'),
        ];
    }
}
