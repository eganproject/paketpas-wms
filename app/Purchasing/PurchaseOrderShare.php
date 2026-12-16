<?php

namespace App\Purchasing;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\URL;

/**
 * Mengirim PO ke pemasok yang tidak memakai Paketpas: PDF, tautan PDF
 * bertanda tangan (bisa dibuka tanpa login, kedaluwarsa), dan tautan
 * WhatsApp (wa.me) yang pesannya sudah terisi.
 *
 * Hanya PO yang sudah dipesan (bukan draf/batal) yang punya tautan publik
 * dan tombol WhatsApp: draf belum disetujui.
 */
class PurchaseOrderShare
{
    /** Masa berlaku tautan PDF untuk pemasok. */
    public const LINK_DAYS = 60;

    /** Baris barang paling banyak di teks WhatsApp; sisanya dirujuk ke PDF. */
    public const WHATSAPP_LINES = 25;

    public static function canShare(PurchaseOrder $order): bool
    {
        return ! in_array($order->status, [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_CANCELLED], true);
    }

    /**
     * Data tombol di halaman PO. Butuh supplier dan items.(material|product) dimuat.
     *
     * @return array<string, mixed>
     */
    public static function forPage(PurchaseOrder $order): array
    {
        $share = self::canShare($order);
        $public = $share ? self::publicUrl($order) : null;

        return [
            'pdf_url' => route('admin.purchase-orders.pdf', $order),
            'public_url' => $public,
            'whatsapp_url' => $share ? self::whatsappUrl($order, $public) : null,
            'supplier_phone' => self::phone($order->supplier?->phone),
            'link_days' => self::LINK_DAYS,
        ];
    }

    public static function publicUrl(PurchaseOrder $order): string
    {
        return URL::temporarySignedRoute('purchase-orders.shared', now()->addDays(self::LINK_DAYS), [
            'tenant' => $order->tenant_id,
            'purchaseOrder' => $order->id,
        ]);
    }

    /** Nomor HP Indonesia -> format wa.me (62…); null bila tidak terbaca. */
    public static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if ($digits === '' || strlen($digits) < 8) {
            return null;
        }

        return match (true) {
            str_starts_with($digits, '62') => $digits,
            str_starts_with($digits, '0') => '62'.substr($digits, 1),
            str_starts_with($digits, '8') => '62'.$digits,
            default => $digits,
        };
    }

    public static function whatsappUrl(PurchaseOrder $order, ?string $publicUrl = null): string
    {
        $phone = self::phone($order->supplier?->phone);

        return 'https://wa.me/'.($phone ?? '').'?text='.rawurlencode(self::message($order, $publicUrl ?? self::publicUrl($order)));
    }

    public static function message(PurchaseOrder $order, string $publicUrl): string
    {
        $tenant = Tenant::query()->whereKey($order->tenant_id)->value('name');
        $greeting = $order->supplier?->contact_name ?: $order->supplier?->name ?: 'Bapak/Ibu';
        $lines = [];

        foreach ($order->items->take(self::WHATSAPP_LINES)->values() as $index => $item) {
            $lines[] = ($index + 1).'. '.self::itemLabel($item).' — '.self::quantity($item->quantity).' '.$item->unit;
        }

        if ($order->items->count() > self::WHATSAPP_LINES) {
            $lines[] = '… dan '.($order->items->count() - self::WHATSAPP_LINES).' barang lain (lihat PDF).';
        }

        $text = "Halo {$greeting},\n\nKami dari {$tenant} ingin memesan barang berikut (PO {$order->code}, ".$order->date->translatedFormat('d M Y')."):\n"
            .implode("\n", $lines)
            ."\n\nTotal: Rp ".number_format((float) $order->total, 0, ',', '.');

        if ($order->expected_date) {
            $text .= "\nDiharapkan datang: ".$order->expected_date->translatedFormat('d M Y');
        }

        return $text."\n\nPDF PO: {$publicUrl}\n\nMohon konfirmasi ketersediaan dan perkiraan kirimnya. Terima kasih.";
    }

    public static function pdf(PurchaseOrder $order): \Barryvdh\DomPDF\PDF
    {
        $order->loadMissing(['supplier', 'warehouse', 'user:id,name', 'items.material:id,code,name,unit', 'items.product:id,sku,name,unit']);

        return Pdf::loadView('pdf.purchase-order', [
            'order' => $order,
            'tenant' => Tenant::query()->find($order->tenant_id),
        ])->setPaper('a4');
    }

    public static function filename(PurchaseOrder $order): string
    {
        return 'PO-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $order->code).'.pdf';
    }

    public static function itemLabel(PurchaseOrderItem $item): string
    {
        $model = $item->isMaterial() ? $item->material : $item->product;

        if (! $model) {
            return '-';
        }

        return trim($model->name.' ('.($item->isMaterial() ? $model->code : $model->sku).')');
    }

    public static function quantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, ',', '.'), '0'), ',');
    }
}
