<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Outbound;
use App\Models\OutboundBundle;
use App\Models\OutboundItem;
use App\Models\ShipmentOrder;
use App\Services\OutboundScanService;
use App\Services\ShipmentOrderResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Stasiun packing pesanan marketplace.
 *
 * Satu halaman dipakai berulang: scan resi, scan barangnya, lalu layar
 * langsung kembali menunggu resi berikutnya. Stasiun ini hanya memverifikasi
 * isi paket — pengirimannya dikerjakan di antrean "Serah Terima Paket", supaya
 * operator tidak pernah berhenti untuk mengurus dokumen.
 */
class OutboundMarketplaceController extends Controller implements HasMiddleware
{
    public function __construct(
        protected ShipmentOrderResolver $resolver,
        protected OutboundScanService $scanner,
    ) {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:outbounds.create', only: ['create', 'store']),
            new Middleware('can:outbounds.scan', only: ['create', 'store']),
        ];
    }

    public function create(Request $request): View
    {
        // "Lanjutkan scan" dari dokumen atau daftar Belum Selesai Discan
        // membuka stasiun ini di resinya. Resi yang sudah pernah discan
        // langsung dibuka; yang belum tetap harus discan dari labelnya.
        // Penjualan Manual yang dibuka dari dokumennya ("Kemas di QC Kemas")
        // langsung dibuka juga: nomor dokumennya sudah pasti benar.
        $draft = $request->filled('outbound')
            ? (Outbound::stillScanning()->whereKey($request->integer('outbound'))->first()
                ?? Outbound::query()->where('type', Outbound::TYPE_REGULAR)->where('status', Outbound::STATUS_DRAFT)
                    ->whereKey($request->integer('outbound'))->first())
            : null;

        return view('admin.outbounds.marketplace', [
            'resume' => $draft && ($draft->isResiVerified() || ! $draft->isMarketplace()) ? $draft->packingCode() : null,
            'expected' => $draft && ! $draft->isResiVerified() ? $draft->packingCode() : null,
            // Hanya yang scannya belum tuntas; yang sudah lengkap ada di
            // antrean serah terima, bukan pekerjaan stasiun ini lagi.
            'pending' => Outbound::stillScanning()->latest('id')->take(5)->get(),
            'handoverCount' => Outbound::awaitingHandover()->count(),
            // Pengaturan Modul › Pesanan: isi jumlah sekaligus boleh/tidak.
            'allowQuantity' => (bool) module_setting('orders.scan_allow_quantity'),
        ]);
    }

    /**
     * Scan resi: cari ke pesanan gudang, bentuk dokumennya, lalu kirim balik
     * daftar barang yang harus discan berikut alamat endpoint lanjutannya.
     */
    public function store(Request $request): JsonResponse
    {
        $code = $request->validate([
            'code' => ['required', 'string', 'max:191'],
        ])['code'];

        $order = $this->resolver->resolve($code);

        if (! $order) {
            // Penjualan Manual dikemas lewat jalur yang sama: nomor
            // dokumennya yang discan, karena tidak punya resi marketplace.
            $manual = $this->manualDocument($code);

            if ($manual) {
                return $this->payload($this->openManualDocument($manual), null);
            }

            throw ValidationException::withMessages([
                'code' => 'Resi tidak ditemukan. Pesanan Shopee/TikTok muncul setelah resinya terbit dan SKU-nya dipetakan; untuk Penjualan Manual scan nomor dokumennya (OUT-...).',
            ]);
        }

        // Diperiksa sebelum dokumen dibentuk: paket batal tidak boleh dibuka
        // sama sekali, karena setiap unit yang discan akan berakhir sebagai
        // stok yang berkurang untuk pesanan yang tidak akan pernah berangkat.
        if ($order->isCancelled()) {
            throw ValidationException::withMessages([
                'code' => 'Pesanan dibatalkan pembeli · kembalikan barang ke rak',
            ]);
        }

        return $this->payload($this->documentFor($order), $order);
    }

    protected function payload(Outbound $outbound, ?ShipmentOrder $order): JsonResponse
    {
        // Stok gudang pengirim, bukan total semua gudang.
        $warehouseStock = \App\Models\WarehouseStock::goodIn($outbound->warehouseId(), $outbound->items->pluck('product_id'));

        return response()->json([
            'outbound' => [
                'id' => $outbound->id,
                'code' => $outbound->code,
                // Penjualan Manual tidak punya resi: nomor dokumennya yang tampil.
                'tracking_number' => $outbound->packingCode(),
                'marketplace' => $outbound->marketplace ?: ($order ? null : 'Penjualan Manual'),
                'recipient' => $outbound->recipient,
                'order_number' => $order?->order_number,
            ],
            // Stok ikut dikirim supaya operator tahu sejak resi discan bila ada
            // barang yang tidak cukup — bukan setelah semuanya terlanjur discan.
            'items' => $outbound->items->map(fn (OutboundItem $item) => [
                'id' => $item->id,
                'sku' => $item->product->sku,
                'name' => $item->product->name,
                'barcode' => $item->product->barcode,
                'image_url' => $item->product->image_url,
                'unit' => $item->product->unit,
                'stock' => $warehouseStock[$item->product_id] ?? 0,
                'quantity' => $item->quantity,
            ])->values(),
            // Paket yang menghasilkan baris di atas. Yang discan tetap
            // barangnya, tetapi operator perlu tahu ia sedang merakit paket —
            // tanpa ini layar hanya menampilkan barang lepas yang jumlahnya
            // tidak cocok dengan apa pun yang tertulis di label paket.
            'bundles' => $outbound->bundles->map(fn (OutboundBundle $bundle) => [
                'sku' => $bundle->bundle?->sku,
                'name' => $bundle->bundle?->name,
                'quantity' => $bundle->quantity,
                'composition' => $bundle->composition,
            ])->values(),
            'progress' => $this->scanner->progress($outbound),
            // Slot sortir bila resi ini ikut picking gelombang: packer tahu
            // di slot mana barangnya menunggu.
            'pick_batch' => $order ? app(\App\Picking\BatchPicker::class)->slotFor($order) : null,
            'urls' => [
                'item' => route('admin.outbounds.scan.item', $outbound),
                'damaged' => route('admin.outbounds.scan.damaged', $outbound),
                'detail' => route('admin.outbounds.show', $outbound),
            ],
        ]);
    }

    /** Dokumen Penjualan Manual dari nomor dokumen yang discan. */
    protected function manualDocument(string $code): ?Outbound
    {
        $code = strtoupper(preg_replace('/\s+/', '', $code) ?? '');

        if ($code === '') {
            return null;
        }

        return Outbound::query()
            ->where('type', Outbound::TYPE_REGULAR)
            ->whereRaw('UPPER(code) = ?', [$code])
            ->first();
    }

    /**
     * Buka Penjualan Manual di stasiun. Barisnya tidak diubah (isinya
     * ditentukan dokumen), hanya ditandai sudah discan sehingga setelah
     * barangnya lengkap paketnya masuk antrean Serah Terima seperti paket
     * marketplace.
     */
    protected function openManualDocument(Outbound $outbound): Outbound
    {
        return DB::transaction(function () use ($outbound) {
            $outbound = Outbound::query()->with('items')->whereKey($outbound->id)->lockForUpdate()->firstOrFail();

            $reason = match (true) {
                $outbound->isPosted() => "Dokumen {$outbound->code} sudah diproses.",
                $outbound->isPending() => "Dokumen {$outbound->code} sedang menunggu persetujuan. Tarik dulu pengajuannya untuk dikemas di sini.",
                $outbound->isRejected() => "Dokumen {$outbound->code} ditolak penyetuju · buka dokumennya untuk diperbaiki dulu.",
                ! $outbound->isEditable() => "Dokumen {$outbound->code} tidak bisa dikemas lagi.",
                $outbound->items->isEmpty() => "Dokumen {$outbound->code} belum berisi barang · lengkapi dulu di Penjualan Manual.",
                $outbound->isResiVerified() && $outbound->isFullyScanned() => "Dokumen sudah selesai discan · menunggu diproses ({$outbound->code})",
                default => null,
            };

            if ($reason !== null) {
                throw ValidationException::withMessages(['code' => $reason]);
            }

            $lines = $outbound->items->map(fn (OutboundItem $item) => [
                'product_id' => $item->product_id,
                'quantity' => $item->quantity - $item->scanned_quantity,
            ])->all();

            if ($shortages = $this->scanner->stockShortages($lines, $outbound->warehouseId())) {
                throw ValidationException::withMessages(['code' => $shortages]);
            }

            $outbound->forceFill(['resi_verified_at' => $outbound->resi_verified_at ?? now()])->save();

            return $outbound->load('items.product', 'bundles.bundle');
        });
    }

    /**
     * Ambil dokumen draft yang sudah ada untuk resi ini, atau buat baru dari
     * data import. Resi langsung ditandai terverifikasi karena baru saja discan.
     */
    protected function documentFor(ShipmentOrder $order): Outbound
    {
        // Baris pesanannya dikunci lebih dulu: dua stasiun QC yang memindai
        // resi yang sama pada saat bersamaan tidak boleh sama-sama membuat
        // dokumen baru untuknya. Yang kedua menunggu, lalu memakai dokumen
        // yang dibuat yang pertama.
        return DB::transaction(function () use ($order) {
            ShipmentOrder::whereKey($order->getKey())->lockForUpdate()->first();

            return $this->openDocumentFor($order);
        });
    }

    protected function openDocumentFor(ShipmentOrder $order): Outbound
    {
        $existing = Outbound::with('items')
            ->where('shipment_order_id', $order->id)
            ->orWhere('tracking_number', $order->tracking_number)
            ->latest('id')
            ->first();

        if ($existing && ! $existing->isEditable()) {
            throw ValidationException::withMessages([
                'code' => "Resi ini sudah diproses pada dokumen {$existing->code}.",
            ]);
        }

        // Paket yang scannya sudah tuntas tidak boleh dibuka ulang.
        //
        // Dokumennya masih berstatus draft karena menunggu diproses di
        // antrean, dan tanpa penjagaan ini scan resi kedua akan menghapus
        // seluruh baris barangnya lalu membuatnya dari nol — hasil QC yang
        // sudah selesai hilang tanpa pemberitahuan. Kejadian ini gampang
        // terjadi tanpa disengaja: setelah paket ditutup layar kembali
        // menunggu resi, sementara label yang sama masih di depan kamera.
        if ($existing && $existing->isResiVerified() && $existing->items->isNotEmpty()
            && $existing->items->every(fn (OutboundItem $item) => $item->isFullyScanned())) {
            throw ValidationException::withMessages([
                'code' => "Resi sudah selesai discan · menunggu diproses ({$existing->code})",
            ]);
        }

        // Baris barang selalu diambil ulang dari pesanan gudang agar sesuai pesanan.
        // Paket bundling sudah dipecah menjadi barang isinya oleh resolver.
        $lines = $this->resolver->toOutboundLines($order);

        // Resi tanpa barang sama sekali (baris pesanannya kosong) tidak dibuka: tidak ada yang bisa discan, sehingga layar
        // tertahan di tahap scan barang tanpa jalan keluar.
        if ($lines->items === []) {
            throw ValidationException::withMessages([
                'code' => 'Resi ini tidak berisi barang · periksa pesanannya di marketplace',
            ]);
        }

        // Paket yang stoknya tidak cukup tidak dibuka sama sekali: lebih baik
        // ditolak sebelum ada yang discan daripada tersangkut di tengah.
        //
        // Yang diperiksa adalah barang hasil pemecahan, bukan SKU paketnya —
        // sehingga pesannya menyebut komponen mana yang kurang, yang memang
        // satu-satunya hal yang bisa ditindaklanjuti operator.
        if ($shortages = $this->scanner->stockShortages($lines->items, $order->warehouseId())) {
            throw ValidationException::withMessages([
                'code' => $shortages,
            ]);
        }

        return DB::transaction(function () use ($order, $existing, $lines) {
            $outbound = $existing ?? new Outbound([
                'code' => Outbound::nextCode(),
                'date' => now()->toDateString(),
                'type' => Outbound::TYPE_MARKETPLACE,
                'user_id' => auth()->id(),
            ]);

            $outbound->fill([
                // Paket dikirim dari gudang pengirim pesanannya.
                'warehouse_id' => $order->warehouseId(),
                'recipient' => $order->buyer_name ?: ($order->store_name ?: 'Pembeli marketplace'),
                'tracking_number' => $order->tracking_number,
                'shipment_order_id' => $order->id,
                'status' => Outbound::STATUS_DRAFT,
                'resi_verified_at' => now(),
            ])->save();

            // Scan ulang resi yang baru setengah discan melanjutkan hitungan
            // terakhir, bukan mengulang dari nol. Barisnya tetap ditulis ulang
            // dari data import (pesanannya bisa berubah), tetapi unit yang
            // sudah discan dibawa — tidak pernah melebihi jumlah pesanan.
            $scanned = $existing
                ? $existing->items->groupBy('product_id')->map(fn ($items) => (int) $items->sum('scanned_quantity'))
                : collect();

            // Picking gelombang: barang yang sudah lengkap disortir ke slot resi
            // ini dianggap sudah discan, bila setelannya menyala.
            foreach (app(\App\Picking\BatchPicker::class)->sortedQuantities($order) as $productId => $sorted) {
                $scanned[$productId] = max((int) ($scanned[$productId] ?? 0), $sorted);
            }

            $outbound->items()->delete();
            $outbound->bundles()->delete();
            $outbound->items()->createMany(array_map(fn (array $line) => array_merge($line, [
                'scanned_quantity' => min($scanned[$line['product_id']] ?? 0, (int) $line['quantity']),
            ]), $lines->items));
            $outbound->bundles()->createMany($lines->bundles);

            return $outbound->load('items.product', 'bundles.bundle');
        });
    }
}
