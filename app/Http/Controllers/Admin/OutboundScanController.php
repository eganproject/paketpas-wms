<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DamagedDisposal;
use App\Models\Outbound;
use App\Models\OutboundItem;
use App\Models\StockMovement;
use App\Services\ApprovalService;
use App\Services\OutboundScanService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Verifikasi pengiriman marketplace: scan resi lalu scan barang.
 *
 * Endpoint scan mengembalikan JSON supaya panel bisa diperbarui seketika
 * tanpa memuat ulang halaman.
 */
class OutboundScanController extends Controller implements HasMiddleware
{
    public function __construct(protected OutboundScanService $scanner, protected ApprovalService $approvals)
    {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:outbounds.scan'),
        ];
    }

    public function show(Outbound $outbound): View|RedirectResponse
    {
        if (! $outbound->usesPackingFlow()) {
            return redirect()
                ->route('admin.outbounds.show', $outbound)
                ->with('error', "Scan nomor dokumen {$outbound->code} di QC Kemas untuk mengemas penjualan manual ini.");
        }

        // Satu layar untuk QC: dokumen yang berasal dari data import dibuka
        // di QC Kemas pada resinya. Halaman verifikasi per dokumen tinggal
        // dipakai untuk dokumen marketplace yang dibuat manual (tanpa data
        // import), yang tidak bisa dicari stasiun lewat resinya.
        if (($outbound->shipment_order_id && filled($outbound->tracking_number) || ! $outbound->isMarketplace())
            && request()->user()->can('outbounds.create')
            && Outbound::stillScanning()->whereKey($outbound->getKey())->exists()) {
            return redirect()->route('admin.outbounds.marketplace', ['outbound' => $outbound->id]);
        }

        $outbound->load('items.product', 'bundles.bundle');

        // Nomor pesanan dan nama toko di kepala halaman scan.
        $outbound->load('shipmentOrder');

        return view('admin.outbounds.scan', [
            'outbound' => $outbound,
            'progress' => $this->scanner->progress($outbound),
        ]);
    }

    public function resi(Request $request, Outbound $outbound): JsonResponse
    {
        $code = $this->code($request);

        $result = $this->scanner->verifyResi($outbound, $code);

        return response()->json($result + ['progress' => $this->scanner->progress($outbound)]);
    }

    public function item(Request $request, Outbound $outbound): JsonResponse
    {
        $code = $this->code($request);

        // Pesanan borongan cukup discan sekali dengan menyebut jumlahnya.
        // Tanpa jumlah, satu scan tetap berarti satu unit.
        $request->validate([
            'quantity' => ['nullable', 'integer', 'min:1', 'max:9999'],
        ]);

        $quantity = max(1, (int) $request->input('quantity', 1));

        // Pengaturan Modul › Pesanan: klien bisa mewajibkan scan satu per satu.
        if ($quantity > 1 && ! module_setting('orders.scan_allow_quantity')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'quantity' => 'Isi jumlah sekaligus dimatikan di Pengaturan Modul. Scan barangnya satu per satu.',
            ]);
        }

        $outbound->load('items.product');

        $result = $this->scanner->scanItem($outbound, $code, $quantity);

        return response()->json($result + ['progress' => $this->scanner->progress($outbound)]);
    }

    /**
     * Unit yang ketahuan rusak saat QC: pindahkan dari stok layak jual ke stok
     * karantina saat itu juga, lalu petugas mengambil unit pengganti dari rak.
     *
     * Langsung diproses tanpa antre persetujuan: unitnya tidak keluar gudang,
     * hanya berpindah saldo, dan dokumennya mencatat siapa dan kenapa. Bila
     * ternyata tidak rusak, dokumen "Diperbaiki" mengembalikannya.
     */
    public function damaged(Request $request, Outbound $outbound): JsonResponse
    {
        $data = $request->validate([
            'outbound_item_id' => ['required', 'integer'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        if ($outbound->isPosted()) {
            throw ValidationException::withMessages(['code' => "Dokumen {$outbound->code} sudah diproses. Catat barang rusak lewat menu Stok Karantina."]);
        }

        /** @var OutboundItem|null $item */
        $item = $outbound->items()->with('product')->whereKey($data['outbound_item_id'])->first();

        if (! $item || ! $item->product) {
            throw ValidationException::withMessages(['code' => 'Barang tidak ada pada paket ini.']);
        }

        $quantity = max(1, (int) ($data['quantity'] ?? 1));
        $packing = $outbound->packingCode();

        $disposal = DB::transaction(function () use ($item, $quantity, $data, $packing, $outbound) {
            $disposal = DamagedDisposal::create([
                'code' => DamagedDisposal::nextCode(),
                // Unit rusak ada di gudang tempat paket ini dikemas.
                'warehouse_id' => $outbound->warehouse_id,
                'date' => now()->toDateString(),
                'bucket' => StockMovement::BUCKET_GOOD,
                'action' => DamagedDisposal::ACTION_WRITE_OFF,
                'note' => trim("Temuan rusak saat QC {$packing}. ".($data['note'] ?? '')),
                'status' => DamagedDisposal::STATUS_DRAFT,
                'user_id' => auth()->id(),
            ]);

            $disposal->items()->create(['product_id' => $item->product_id, 'quantity' => $quantity]);

            // Stok yang tidak cukup menggagalkan seluruh transaksi, jadi tidak
            // ada draft yatim yang tertinggal. Klien bisa meminta temuan QC
            // diajukan dulu (Pengaturan Modul); penyetuju tetap langsung.
            $instant = (bool) module_setting(DamagedDisposal::SETTING_QC_DAMAGE_INSTANT)
                || auth()->user()->can('disposals.approve');

            $instant
                ? $this->approvals->submitAndApprove($disposal->load('items.product'))
                : $this->approvals->submit($disposal->load('items.product'));

            return $disposal;
        });

        // Sisa stok di gudang paket ini, sama dengan yang dipakai saat scan.
        $stock = \App\Models\WarehouseStock::goodFor($item->product->refresh(), (int) $outbound->warehouse_id);
        $posted = $disposal->refresh()->isPosted();

        return response()->json([
            'message' => $posted
                ? "{$quantity} {$item->product->unit} {$item->product->name} dipindah ke karantina ({$disposal->code}). Ambil unit pengganti dari rak."
                : "Temuan rusak {$item->product->name} diajukan ({$disposal->code}) dan menunggu penyetuju. Sisihkan unitnya dan ambil pengganti dari rak.",
            'posted' => $posted,
            'disposal' => ['id' => $disposal->id, 'code' => $disposal->code],
            'item' => ['id' => $item->id, 'stock' => $stock],
            'progress' => $this->scanner->progress($outbound->load('items.product')),
        ]);
    }

    public function reset(Outbound $outbound): RedirectResponse
    {
        $this->scanner->reset($outbound);

        return back()->with('success', 'Progres scan direset. Mulai kembali dari scan resi.');
    }

    protected function code(Request $request): string
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:191'],
        ])['code'];
    }
}
