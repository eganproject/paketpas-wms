<?php

namespace App\Modules\Definitions;

use App\Automation\EmailList;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Pengingat batas kirim marketplace. Lihat docs/OTOMATISASI.md. */
class ShipSla extends ModuleDefinition
{
    public const ENABLED = 'ship_sla.enabled';

    public function key(): string
    {
        return 'ship_sla';
    }

    public function label(): string
    {
        return 'Otomatisasi: Pengingat Batas Kirim';
    }

    public function description(): string
    {
        return 'Pesanan yang mendekati atau lewat batas kirim muncul di Dashboard dan dikirim lewat email ke kepala gudang (pengguna dengan izin "Menerima email pengingat batas kirim pesanan").';
    }

    public function order(): int
    {
        return 93;
    }

    public function settings(): array
    {
        return [
            Setting::boolean(self::ENABLED, 'Nyalakan pengingat batas kirim')
                ->help('Diperiksa tiap 10 menit. Satu resi diingatkan sekali; bila batas kirimnya berubah, diingatkan lagi.'),
            Setting::integer('ship_sla.warn_hours', 'Ingatkan mulai')
                ->default(6)->min(1)->max(72)->suffix('jam sebelum batas kirim')->requires(self::ENABLED),
            Setting::text('ship_sla.extra_recipients', 'Email tambahan')
                ->maxLength(1000)->validateWith([EmailList::rule()])->requires(self::ENABLED)
                ->help('Opsional, mis. grup email gudang. Pisahkan dengan koma.'),
        ];
    }
}
