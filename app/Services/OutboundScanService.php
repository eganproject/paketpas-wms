<?php

namespace App\Services;

use App\Models\Outbound;
use App\Models\OutboundBundle;
use App\Models\OutboundItem;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Support\BundledLines;
use App\Support\NormalizesScanCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alur verifikasi pengiriman marketplace.
 *
 * Urutannya wajib: resi discan lebih dulu, baru barang boleh discan. Dokumen
 * hanya bisa diproses setelah keduanya tuntas.
 */
class OutboundScanService
{
    use NormalizesScanCode;

    public function __construct(protected ShipmentOrderResolver $resolver)
    {
    }

    /**
     * Scan resi.
     *
     * Sistem mencari nomor resi ke pesanan gudang lebih dulu. Bila
     * ditemukan, daftar barang yang harus discan diambil dari sana sehingga
     * yang diverifikasi adalah isi pesanan sebenarnya, bukan input manual.
     *
     * @return array<string, mixed>
     */
    public function verifyResi(Outbound $outbound, string $code): array
    {
        $this->guardScannable($outbound);

        if (blank($outbound->tracking_number)) {
            throw ValidationException::withMessages([
                'code' => 'Dokumen ini belum memiliki nomor resi.',
            ]);
        }

        if ($outbound->isResiVerified()) {
            throw ValidationException::withMessages([
                'code' => 'Resi sudah diverifikasi sebelumnya.',
            ]);
        }

        if ($this->normalize($code) !== $this->normalize($outbound->tracking_number)) {
            throw ValidationException::withMessages([
                'code' => 'Resi tidak cocok dengan dokumen ini.',
            ]);
        }

        $message = 'Resi terverifikasi. Silakan lanjutkan scan barang.';

        if ($order = $this->resolver->resolve($code)) {
            $synced = $this->syncItemsFromImport($outbound, $order);

            $message = $synced
                ? "Resi cocok dengan pesanan toko ({$order->order_number}). {$synced} baris barang diambil dari pesanan."
                : "Resi terverifikasi dan cocok dengan pesanan toko ({$order->order_number}).";
        }

        $outbound->forceFill(['resi_verified_at' => now()])->save();

        return [
            'message' => $message,
            'resi_verified' => true,
        ];
    }

    /**
     * Ganti baris dokumen dengan isi pesanan hasil import.
     *
     * Paket sudah dipecah oleh resolver, jadi yang ditulis ke baris dokumen
     * selalu barang nyata. Paket asalnya ikut disimpan terpisah — keduanya
     * ditulis dalam satu transaksi supaya dokumen tidak pernah berada dalam
     * keadaan yang barangnya sudah berganti tetapi keterangannya belum.
     *
     * @return int Jumlah baris yang diambil, 0 bila isinya sudah sama.
     */
    protected function syncItemsFromImport(Outbound $outbound, ShipmentOrder $order): int
    {
        $lines = $this->resolver->toOutboundLines($order);

        if ($this->signatureOf($outbound) === $lines->signature()) {
            // Isinya sudah sama, tetapi tautannya tetap dicatat: nama
            // marketplace dan status batal dibaca lewat tautan ini.
            if ($outbound->shipment_order_id !== $order->id) {
                $outbound->forceFill(['shipment_order_id' => $order->id])->save();
            }

            return 0;
        }

        DB::transaction(function () use ($outbound, $order, $lines) {
            $outbound->items()->delete();
            $outbound->bundles()->delete();
            $outbound->items()->createMany($lines->items);
            $outbound->bundles()->createMany($lines->bundles);
            $outbound->forceFill(['shipment_order_id' => $order->id])->save();
        });

        $outbound->load('items.product', 'bundles.bundle');

        return count($lines->items);
    }

    /**
     * Sidik jari isi dokumen yang tersimpan sekarang, dalam bentuk yang sama
     * dengan hasil pemecahan paket — supaya keduanya bisa dibandingkan.
     */
    protected function signatureOf(Outbound $outbound): string
    {
        $outbound->loadMissing('items', 'bundles');

        return (new BundledLines(
            $outbound->items->map(fn (OutboundItem $item) => [
                'product_id' => $item->product_id,
                'quantity' => $item->quantity,
            ])->all(),
            $outbound->bundles->map(fn (OutboundBundle $bundle) => [
                'bundle_id' => $bundle->bundle_id,
                'quantity' => $bundle->quantity,
            ])->all(),
        ))->signature();
    }

    /**
     * Scan barang. Satu scan menambah satu unit, kecuali jumlahnya disebut.
     *
     * Kode yang discan dicocokkan ke dua kolom pada master barang: barcode
     * lebih dulu, lalu SKU. Barang tanpa barcode tetap bisa discan memakai
     * SKU-nya.
     *
     * @return array<string, mixed>
     */
    public function scanItem(Outbound $outbound, string $code, int $quantity = 1): array
    {
        $this->guardScannable($outbound);

        if ($quantity < 1) {
            throw ValidationException::withMessages([
                'code' => 'Jumlah scan minimal 1.',
            ]);
        }

        // Inti aturannya: barang tidak boleh discan sebelum resi diverifikasi.
        if (! $outbound->isResiVerified()) {
            throw ValidationException::withMessages([
                'code' => 'Scan resi terlebih dahulu sebelum scan barang.',
            ]);
        }

        $needle = $this->normalize($code);

        if ($needle === '') {
            throw ValidationException::withMessages([
                'code' => 'Kode tidak terbaca. Ulangi scan pada barang.',
            ]);
        }

        $matchedField = null;

        $item = $outbound->items->first(function (OutboundItem $item) use ($needle, &$matchedField) {
            $field = $this->matchField($item->product, $needle);

            if ($field !== null) {
                $matchedField = $field;
            }

            return $field !== null;
        });

        if (! $item) {
            throw ValidationException::withMessages([
                'code' => $this->explainUnknownCode($code, $needle),
            ]);
        }

        if ($item->isFullyScanned()) {
            throw ValidationException::withMessages([
                'code' => "{$item->product->sku} sudah lengkap · {$item->quantity} {$item->product->unit}",
            ]);
        }

        // Pesanan borongan discan sekali lalu jumlahnya disebut, bukan
        // dipindai seratus kali. Yang tidak boleh adalah menyebut lebih
        // banyak daripada yang diminta pesanan.
        $remaining = $item->quantity - $item->scanned_quantity;

        if ($quantity > $remaining) {
            throw ValidationException::withMessages([
                'code' => "{$item->product->sku} sisa {$remaining} {$item->product->unit} · tidak bisa +{$quantity}",
            ]);
        }

        // Barang yang stoknya tidak tercatat tidak boleh keluar. Diperiksa
        // ulang di sini karena stok bisa habis oleh paket lain setelah resi
        // ini dibuka.
        $have = \App\Models\WarehouseStock::goodFor($item->product, (int) $outbound->warehouse_id);

        if ($have < $item->quantity) {
            throw ValidationException::withMessages([
                'code' => $this->shortageMessage($item->product, $item->quantity, $have),
            ]);
        }

        // Kenaikannya bersyarat di database: scanner yang terpicu dua kali
        // mengirim dua permintaan hampir bersamaan, dan keduanya membaca sisa
        // yang sama dari memori. Tanpa syarat ini hitungannya bisa melewati
        // jumlah pesanan.
        $applied = OutboundItem::whereKey($item->getKey())
            ->whereRaw('scanned_quantity + ? <= quantity', [$quantity])
            ->increment('scanned_quantity', $quantity);

        if ($applied === 0) {
            $item->refresh();

            throw ValidationException::withMessages([
                'code' => "{$item->product->sku} sudah {$item->scanned_quantity}/{$item->quantity} · scan ganda diabaikan",
            ]);
        }

        // Model yang sama ada di $outbound->items, jadi nilainya diperbarui di
        // memori dan dokumen tidak perlu dimuat ulang dari database.
        $item->scanned_quantity += $quantity;
        $item->syncOriginalAttribute('scanned_quantity');

        return [
            // SKU, bukan nama barang: nama bisa sepanjang "KABEL BINTIK 0.5MM
            // X 100M HIJAU" dan operator memegang labelnya, bukan membaca
            // katalog. Yang dicari hanya "yang mana" dan "berapa lagi".
            'message' => ($quantity > 1 ? "+{$quantity} · " : '')
                ."{$item->product->sku} · {$item->scanned_quantity}/{$item->quantity} {$item->product->unit}",
            'matched_by' => $matchedField,
            'sku' => $item->product->sku,
            'item_id' => $item->id,
            'completed' => $item->isFullyScanned(),
        ];
    }

    /**
     * Barang pada pesanan yang stoknya tidak mencukupi.
     *
     * Dipakai sebelum paket dibuka, supaya operator tidak terlanjur men-scan
     * paket yang tidak akan bisa dikirim.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, string>
     */
    public function stockShortages(array $lines, ?int $warehouseId = null): array
    {
        $needed = collect($lines)
            ->groupBy('product_id')
            ->map(fn ($group) => (int) $group->sum('quantity'));

        // Yang dihitung saldo gudang pengirim, bukan total semua gudang.
        $warehouseId ??= \App\Models\Warehouse::defaultId();
        $have = \App\Models\WarehouseStock::goodIn($warehouseId, $needed->keys());

        return Product::whereIn('id', $needed->keys())
            ->get()
            ->filter(fn (Product $product) => ($have[$product->id] ?? 0) < $needed[$product->id])
            ->map(fn (Product $product) => $this->shortageMessage($product, $needed[$product->id], $have[$product->id] ?? 0))
            ->values()
            ->all();
    }

    /**
     * Satu kalimat untuk stok yang kurang, dengan angka yang bisa ditindak.
     */
    protected function shortageMessage(Product $product, int $needed, int $have): string
    {
        // Sependek mungkin tanpa kehilangan yang bisa ditindak: barang mana,
        // dan apa yang kurang. Operator membacanya sambil memegang paket.
        if ($have < 1) {
            return "Stok {$product->sku} kosong — catat Penerimaan Barang dulu";
        }

        return "Stok {$product->sku} kurang · butuh {$needed}, ada {$have} {$product->unit}";
    }

    /**
     * Kolom mana pada barang yang cocok dengan kode: barcode, SKU, atau tidak
     * sama sekali. Kolom kosong tidak pernah dianggap cocok.
     */
    protected function matchField(Product $product, string $needle): ?string
    {
        foreach (['barcode', 'sku'] as $field) {
            $value = $this->normalize($product->{$field});

            if ($value !== '' && $value === $needle) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Pesan yang menjelaskan kenapa kode ditolak, supaya operator tahu apa
     * yang harus dilakukan alih-alih menebak.
     */
    protected function explainUnknownCode(string $code, string $needle): string
    {
        // Dicari langsung di database agar tidak memuat seluruh master barang.
        $product = Product::findByCode($needle);

        if ($product?->isBundle()) {
            /*
                Paket tidak punya wujud, jadi tidak ada yang bisa discan atas
                namanya — yang dipegang operator selalu barang isinya.

                Perlu jawaban sendiri karena kalimat baku di bawah ("tidak
                termasuk dalam pesanan ini") justru salah di sini: paketnya
                memang dipesan, hanya saja sudah dipecah sejak dokumen dibentuk.
                Operator yang membacanya akan menyangka ia salah paket.
            */
            return "{$product->sku} adalah paket · scan barang isinya satu per satu";
        }

        if ($product) {
            return "{$product->name} (SKU {$product->sku}) tidak termasuk dalam pesanan ini.";
        }

        return "Kode {$code} tidak dikenali sebagai barcode maupun SKU barang mana pun.";
    }

    /**
     * Ulangi proses scan dari awal.
     */
    public function reset(Outbound $outbound): void
    {
        $this->guardScannable($outbound);

        DB::transaction(function () use ($outbound) {
            $outbound->items()->update(['scanned_quantity' => 0]);
            $outbound->forceFill(['resi_verified_at' => null])->save();
        });
    }

    /**
     * Ringkasan progres untuk ditampilkan setelah setiap scan.
     *
     * @return array<string, mixed>
     */
    public function progress(Outbound $outbound): array
    {
        // loadMissing, bukan load: pemanggilnya hampir selalu sudah memuat
        // relasi ini, dan isinya sudah mutakhir di memori.
        $outbound->loadMissing('items', 'bundles.bundle');

        return [
            'resi_verified' => $outbound->isResiVerified(),
            'total' => $outbound->totalQuantity(),
            'scanned' => $outbound->totalScanned(),
            'percentage' => $outbound->scanPercentage(),
            'ready' => $outbound->isReadyToPost(),
            'items' => $outbound->items->map(fn (OutboundItem $item) => [
                'id' => $item->id,
                'scanned' => $item->scanned_quantity,
                'quantity' => $item->quantity,
                'completed' => $item->isFullyScanned(),
            ])->all(),
            // Yang discan tetap barangnya satu per satu; ini hanya keterangan
            // asal-usul, supaya panel bisa menyebut paket apa yang sedang
            // dirakit operator alih-alih menampilkan barang lepas tanpa konteks.
            'bundles' => $outbound->bundles->map(fn (OutboundBundle $bundle) => [
                'sku' => $bundle->bundle?->sku,
                'name' => $bundle->bundle?->name,
                'quantity' => $bundle->quantity,
                'composition' => $bundle->composition,
            ])->all(),
        ];
    }

    protected function guardScannable(Outbound $outbound): void
    {
        if (! $outbound->usesPackingFlow()) {
            throw ValidationException::withMessages([
                'code' => "Penjualan manual ini belum dibuka di QC Kemas · scan nomor dokumennya ({$outbound->code}) di QC Kemas.",
            ]);
        }

        if ($outbound->isPosted()) {
            throw ValidationException::withMessages([
                'code' => 'Dokumen sudah diproses dan tidak bisa discan lagi.',
            ]);
        }

        // Dokumen yang sedang diajukan dikunci: mereset atau menambah scan di
        // sini membuat pengajuan yang sudah lengkap tiba-tiba tidak sah lagi.
        if ($outbound->isPending()) {
            throw ValidationException::withMessages([
                'code' => 'Dokumen sedang menunggu persetujuan. Tarik kembali pengajuannya dulu untuk scan ulang.',
            ]);
        }
    }
}
