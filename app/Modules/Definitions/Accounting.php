<?php

namespace App\Modules\Definitions;

use App\Accounting\AutoJournal;
use App\Accounting\JournalPoster;
use App\Billing\ModuleAccess;
use App\Models\Inbound;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Akuntansi (modul berbayar): jurnal otomatis, laporan keuangan. Lihat docs/MANUFAKTUR.md. */
class Accounting extends ModuleDefinition
{
    public const INBOUND_COUNTER = 'accounting.inbound_counter_account';

    /** Akun lawan barang masuk tanpa PO: system_key => label. */
    public const INBOUND_COUNTER_OPTIONS = [
        'opening_inventory_equity' => 'Ekuitas Saldo Awal Persediaan',
        'other_payable' => 'Utang Usaha Lain-lain',
    ];

    public function key(): string
    {
        return 'accounting';
    }

    public function label(): string
    {
        return 'Akuntansi';
    }

    public function description(): string
    {
        return 'Akun yang dipakai jurnal otomatis.';
    }

    public function order(): int
    {
        return 80;
    }

    public function billingModule(): ?string
    {
        return ModuleAccess::ACCOUNTING;
    }

    public function viewAbility(): string
    {
        return 'accounts.view';
    }

    public function settingsAbility(): string
    {
        return 'accounts.update';
    }

    public function settings(): array
    {
        return [
            Setting::select(self::INBOUND_COUNTER, 'Akun lawan barang masuk tanpa PO', self::INBOUND_COUNTER_OPTIONS)
                ->default('opening_inventory_equity')
                ->help('Barang masuk yang tidak berasal dari PO tidak pernah punya tagihan pemasok. Pilih Ekuitas Saldo Awal Persediaan untuk stok awal/titipan pemilik, atau Utang Usaha Lain-lain bila barangnya masih harus dibayar di luar modul Pembelian. Saat diganti, jurnal barang masuk lama ikut dipindah.'),
        ];
    }

    public function saved(array $changed): void
    {
        if (! in_array(self::INBOUND_COUNTER, $changed, true) || ! JournalPoster::enabled()) {
            return;
        }

        // Jurnal barang masuk lama dibangun ulang dengan akun lawan yang baru.
        $journal = app(AutoJournal::class);
        Inbound::query()->whereNull('purchase_receipt_id')->where('status', Inbound::STATUS_POSTED)
            ->lazyById(200)->each(fn (Inbound $inbound) => $journal->sync($inbound));
    }
}
