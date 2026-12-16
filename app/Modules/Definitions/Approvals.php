<?php

namespace App\Modules\Definitions;

use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/**
 * Persetujuan dokumen stok (modul inti).
 *
 * Bawaannya pengaju yang juga berwenang menyetujui langsung tersetujui.
 * Klien yang butuh pemisahan tugas (maker-checker) mematikannya per jenis
 * dokumen; penjaganya di App\Services\ApprovalService.
 */
class Approvals extends ModuleDefinition
{
    public const TYPES = [
        'inbounds' => 'Barang masuk',
        'outbounds' => 'Penjualan manual',
        'returns' => 'Penerimaan retur',
        'adjustments' => 'Penyesuaian stok',
        'opnames' => 'Stok opname',
        'disposals' => 'Penanganan barang rusak',
    ];

    public function key(): string
    {
        return 'approvals';
    }

    public function label(): string
    {
        return 'Persetujuan Dokumen';
    }

    public function description(): string
    {
        return 'Siapa yang boleh menyetujui dokumen yang menggerakkan stok.';
    }

    public function order(): int
    {
        return 30;
    }

    public function settings(): array
    {
        return collect(self::TYPES)->map(fn (string $label, string $type) => Setting::boolean("approvals.self_approve_{$type}", "{$label}: pengaju boleh menyetujui sendiri")
            ->default(true)
            ->section('Pengaju yang berwenang langsung menyetujui')
            ->help($type === 'outbounds'
                ? 'Bila dimatikan, penjualan manual harus disetujui orang lain. Pengiriman pesanan marketplace lewat Serah Terima tidak terpengaruh.'
                : 'Bila dimatikan, dokumen harus disetujui orang lain selain pengajunya.'))
            ->values()
            ->all();
    }
}
