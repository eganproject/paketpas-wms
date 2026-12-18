<?php

namespace App\Modules\Definitions;

use App\Access\FieldGroup;
use App\Modules\ModuleDefinition;
use App\Modules\Setting;

/** Penjualan & harga (modul inti): pemilik data sensitif harga jual dan laba. */
class Sales extends ModuleDefinition
{
    public function key(): string
    {
        return 'sales';
    }

    public function label(): string
    {
        return 'Penjualan & Harga';
    }

    public function order(): int
    {
        return 15;
    }

    public function description(): string
    {
        return 'Aturan penjualan manual (di luar marketplace).';
    }

    public function settings(): array
    {
        return [
            Setting::boolean('sales.require_sale_amount', 'Penjualan manual wajib isi total harga jual')
                ->default(false)
                ->help('Berlaku untuk pengguna yang boleh melihat harga jual; omzet di Ringkasan Bisnis jadi lengkap.'),
        ];
    }

    public function sensitiveFields(): array
    {
        return [
            'selling_price' => FieldGroup::make('Harga jual & nilai penjualan', [
                'sale_amount', 'total_amount', 'subtotal_amount', 'discount_amount', 'shipping_fee',
                'unit_price', 'channel_price', 'base_price', 'price_pushed', 'previous_price',
                'markup_amount', 'refund_amount', 'revenue', 'manual_revenue',
                // Klaim retur & barang hilang: nilai klaim dihitung dari harga jual.
                'claimed_amount', 'approved_amount', 'received_amount', 'unit_value', 'estimated_value',
            ])->description('Harga jual per barang, total pesanan, omzet, nilai retur, dan nilai klaim.'),
            'profit' => FieldGroup::make('Laba, margin & potongan marketplace', [
                'profit', 'profit_amount', 'margin', 'margin_percent', 'gross_profit', 'net_profit',
                'fee_amount', 'settlement_amount', 'finance_breakdown', 'shipping_cost_amount',
                'manual_other_cost', 'manual_fee_amount', 'manual_shipping_cost', 'manual_voucher_amount',
            ])->description('Laba kotor, margin, potongan dan dana cair dari marketplace.'),
        ];
    }
}
