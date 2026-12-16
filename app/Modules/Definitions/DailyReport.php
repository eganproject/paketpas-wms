<?php

namespace App\Modules\Definitions;

use App\Automation\EmailList;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Laporan harian lewat email ke pemilik. Lihat docs/OTOMATISASI.md. */
class DailyReport extends ModuleDefinition
{
    public const ENABLED = 'daily_report.enabled';

    public const HOUR = 'daily_report.hour';

    public function key(): string
    {
        return 'daily_report';
    }

    public function label(): string
    {
        return 'Otomatisasi: Laporan Harian';
    }

    public function description(): string
    {
        return 'Ringkasan kemarin lewat email: omzet, pesanan, pesanan lewat batas kirim, stok kritis, dan karantina yang menumpuk.';
    }

    public function order(): int
    {
        return 92;
    }

    public function settings(): array
    {
        $hours = [];
        foreach (range(5, 22) as $hour) {
            $hours[sprintf('%02d', $hour)] = sprintf('%02d.00 WIB', $hour);
        }

        return [
            Setting::boolean(self::ENABLED, 'Kirim laporan harian'),
            Setting::select(self::HOUR, 'Jam kirim', $hours)->default('07')->requires(self::ENABLED),
            Setting::text('daily_report.recipients', 'Penerima')
                ->maxLength(1000)->validateWith([EmailList::rule()])->requires(self::ENABLED)
                ->help('Satu atau lebih email, pisahkan dengan koma. Kosong = semua Super Admin yang aktif.'),
            Setting::integer('daily_report.quarantine_threshold', 'Karantina dianggap menumpuk mulai')
                ->default(20)->min(1)->max(100000)->suffix('unit')->requires(self::ENABLED),
        ];
    }
}
