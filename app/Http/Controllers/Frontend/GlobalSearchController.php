<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Carton;
use App\Models\Employee;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\ReturnReceipt;
use App\Models\ShipmentOrder;
use App\Models\StockTransfer;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Cari data dari pencarian cepat (Ctrl K): pesanan, barang, dokumen,
 * pemasok, dan karyawan sekaligus, supaya pengguna tidak perlu membuka
 * halaman daftar lalu menggulir untuk menemukan satu data.
 *
 * Dibuat supaya tetap cepat walau data pesanan terus tumbuh:
 *  - Hanya jenis data yang boleh dilihat pengguna yang dicari (izin
 *    `<modul>.view`; modul yang dimatikan otomatis ikut tertolak).
 *  - Paling banyak LIMIT baris per jenis, tanpa relasi tambahan.
 *  - Tabel besar (pesanan, dokumen) dicocokkan dari awal nomor/kode
 *    (`kode%`), yang bisa memakai indeks; pencocokan di tengah teks
 *    (`%teks%`) hanya untuk tabel master yang kecil (barang, pemasok,
 *    karyawan).
 *  - Data tenant lain tidak pernah ikut: semua model memakai cakupan tenant.
 */
class GlobalSearchController extends Controller
{
    public const LIMIT = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $term = Str::of((string) $request->input('q'))->trim()->limit(60, '')->value();

        if (mb_strlen($term) < 2) {
            return response()->json(['query' => $term, 'groups' => []]);
        }

        $user = $request->user();
        $groups = [];

        foreach ($this->sources() as $source) {
            if (! $user->can($source['can'])) {
                continue;
            }

            $items = $source['query']($term)
                ->limit(self::LIMIT)
                ->get()
                ->map($source['map'])
                ->values()
                ->all();

            if ($items !== []) {
                $groups[] = ['key' => $source['key'], 'label' => $source['label'], 'items' => $items];
            }
        }

        return response()->json(['query' => $term, 'groups' => $groups]);
    }

    /**
     * @return array<int, array{key: string, label: string, can: string, query: callable(string): Builder, map: callable}>
     */
    protected function sources(): array
    {
        return [
            [
                'key' => 'orders',
                'label' => 'Pesanan',
                'can' => 'imports.view',
                'query' => fn (string $term) => ShipmentOrder::query()
                    ->select(['id', 'tracking_number', 'order_number', 'buyer_name', 'store_name', 'marketplace'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'tracking_number', $term)
                        ->orWhere(fn (Builder $q) => $this->prefix($q, 'order_number', $term)))
                    ->latest('id'),
                'map' => fn (ShipmentOrder $order) => [
                    'id' => 'order-'.$order->id,
                    'title' => $order->tracking_number,
                    'subtitle' => collect([$order->order_number, $order->buyer_name, $order->store_name ?: Str::title((string) $order->marketplace)])->filter()->implode(' · '),
                    'href' => route('admin.orders.index', ['search' => $order->tracking_number, 'range' => 'semua', 'buka' => $order->id]),
                    'icon' => 'shopping-cart',
                ],
            ],
            [
                'key' => 'products',
                'label' => 'Barang',
                'can' => 'products.view',
                'query' => fn (string $term) => Product::query()
                    ->select(['id', 'sku', 'name', 'stock'])
                    ->where(fn (Builder $q) => $q->whereLike('sku', "%{$term}%")
                        ->orWhereLike('name', "%{$term}%")
                        ->orWhere('barcode', $term))
                    // SKU yang persis sama tampil paling atas.
                    ->orderByRaw('case when sku = ? then 0 else 1 end', [$term])
                    ->orderBy('name'),
                'map' => fn (Product $product) => [
                    'id' => 'product-'.$product->id,
                    'title' => $product->name,
                    'subtitle' => $product->sku.' · stok '.number_format((int) $product->stock, 0, ',', '.'),
                    'href' => route('admin.products.show', $product),
                    'icon' => 'box',
                ],
            ],
            [
                'key' => 'inbounds',
                'label' => 'Barang Masuk',
                'can' => 'inbounds.view',
                'query' => fn (string $term) => Inbound::query()
                    ->select(['id', 'code', 'reference', 'date', 'status'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'code', $term)->orWhere(fn (Builder $q) => $this->prefix($q, 'reference', $term)))
                    ->latest('id'),
                'map' => fn (Inbound $doc) => $this->document($doc, 'admin.inbounds.show', 'inbound'),
            ],
            [
                'key' => 'cartons',
                'label' => 'Koli',
                'can' => 'inbounds.view',
                'query' => fn (string $term) => Carton::query()
                    ->select(['id', 'code', 'status'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'code', Carton::normalizeScan($term)))
                    ->latest('id'),
                'map' => fn (Carton $carton) => [
                    'id' => 'carton-'.$carton->id,
                    'title' => $carton->code,
                    'subtitle' => 'Koli',
                    'href' => route('admin.cartons.show', $carton),
                    'icon' => 'box',
                ],
            ],
            [
                'key' => 'locations',
                'label' => 'Lokasi Rak',
                'can' => 'locations.view',
                'query' => fn (string $term) => \App\Models\WarehouseLocation::query()
                    ->select(['id', 'code', 'zone', 'name'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'code', \App\Models\WarehouseLocation::normalizeCode($term)))
                    ->orderBy('code'),
                'map' => fn (\App\Models\WarehouseLocation $location) => [
                    'id' => 'location-'.$location->id,
                    'title' => $location->code,
                    'subtitle' => trim('Lokasi rak '.($location->zone ? "· Zona {$location->zone}" : '').' '.($location->name ?? '')),
                    'href' => route('admin.locations.show', $location),
                    'icon' => 'map-pin',
                ],
            ],
            [
                'key' => 'pick-batches',
                'label' => 'Picking Gelombang',
                'can' => 'pick-batches.view',
                'query' => fn (string $term) => \App\Models\PickBatch::query()
                    ->select(['id', 'code', 'status'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'code', $term))
                    ->latest('id'),
                'map' => fn (\App\Models\PickBatch $batch) => [
                    'id' => 'pick-batch-'.$batch->id,
                    'title' => $batch->code,
                    'subtitle' => 'Picking gelombang · '.$batch->statusLabel(),
                    'href' => route('admin.pick-batches.show', $batch),
                    'icon' => 'layers',
                ],
            ],
            [
                'key' => 'outbounds',
                'label' => 'Barang Keluar',
                'can' => 'outbounds.view',
                'query' => fn (string $term) => Outbound::query()
                    ->select(['id', 'code', 'recipient', 'tracking_number', 'date', 'status'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'code', $term)->orWhere(fn (Builder $q) => $this->prefix($q, 'tracking_number', $term)))
                    ->latest('id'),
                'map' => fn (Outbound $doc) => $this->document($doc, 'admin.outbounds.show', 'outbound', $doc->recipient),
            ],
            [
                'key' => 'transfers',
                'label' => 'Pindah Stok',
                'can' => 'transfers.view',
                'query' => fn (string $term) => StockTransfer::query()
                    ->select(['id', 'code', 'date', 'status'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'code', $term))
                    ->latest('id'),
                'map' => fn (StockTransfer $doc) => $this->document($doc, 'admin.transfers.show', 'move'),
            ],
            [
                'key' => 'returns',
                'label' => 'Retur',
                'can' => 'returns.view',
                'query' => fn (string $term) => ReturnReceipt::query()
                    ->select(['id', 'code', 'sender', 'tracking_number', 'date', 'status'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'code', $term)->orWhere(fn (Builder $q) => $this->prefix($q, 'tracking_number', $term)))
                    ->latest('id'),
                'map' => fn (ReturnReceipt $doc) => $this->document($doc, 'admin.returns.show', 'return', $doc->sender),
            ],
            [
                'key' => 'purchase-orders',
                'label' => 'Purchase Order',
                'can' => 'purchase-orders.view',
                'query' => fn (string $term) => PurchaseOrder::query()
                    ->select(['id', 'code', 'reference', 'date', 'status'])
                    ->where(fn (Builder $q) => $this->prefix($q, 'code', $term)->orWhere(fn (Builder $q) => $this->prefix($q, 'reference', $term)))
                    ->latest('id'),
                'map' => fn (PurchaseOrder $doc) => $this->document($doc, 'admin.purchase-orders.show', 'cart-in'),
            ],
            [
                'key' => 'suppliers',
                'label' => 'Pemasok',
                'can' => 'suppliers.view',
                'query' => fn (string $term) => Supplier::query()
                    ->select(['id', 'code', 'name', 'phone'])
                    ->search($term)
                    ->orderBy('name'),
                'map' => fn (Supplier $supplier) => [
                    'id' => 'supplier-'.$supplier->id,
                    'title' => $supplier->name,
                    'subtitle' => collect([$supplier->code, $supplier->phone])->filter()->implode(' · '),
                    'href' => route('admin.suppliers.show', $supplier),
                    'icon' => 'supplier',
                ],
            ],
            [
                'key' => 'employees',
                'label' => 'Karyawan',
                'can' => 'employees.view',
                'query' => fn (string $term) => Employee::query()
                    ->select(['id', 'code', 'name', 'position'])
                    ->search($term)
                    ->orderBy('name'),
                'map' => fn (Employee $employee) => [
                    'id' => 'employee-'.$employee->id,
                    'title' => $employee->name,
                    'subtitle' => collect([$employee->code, $employee->position])->filter()->implode(' · '),
                    'href' => request()->user()->can('attendance.view')
                        ? route('admin.attendance.employee', $employee)
                        : route('admin.employees.edit', $employee),
                    'icon' => 'users',
                ],
            ],
        ];
    }

    /**
     * Cocokkan dari awal teks. Nomor resi dan kode dokumen hampir selalu
     * huruf besar, jadi bentuk huruf besar ikut dicoba supaya hasilnya sama
     * di SQLite (LIKE tidak peka huruf) dan PostgreSQL (LIKE peka huruf),
     * tanpa ILIKE yang tidak bisa memakai indeks.
     */
    protected function prefix(Builder $query, string $column, string $term): Builder
    {
        $escaped = addcslashes($term, '%_\\');
        $upper = mb_strtoupper($escaped);

        return $query->where(fn (Builder $q) => $q
            ->where($column, 'like', $escaped.'%')
            ->when($upper !== $escaped, fn (Builder $q) => $q->orWhere($column, 'like', $upper.'%')));
    }

    /**
     * @return array<string, string|null>
     */
    protected function document($doc, string $route, string $icon, ?string $party = null): array
    {
        return [
            'id' => class_basename($doc).'-'.$doc->id,
            'title' => $doc->code,
            'subtitle' => collect([
                $party,
                $doc->reference ?? null,
                $doc->date ? $doc->date->translatedFormat('j M Y') : null,
                $doc->status_label ?? null,
            ])->filter()->implode(' · '),
            'href' => route($route, $doc),
            'icon' => $icon,
        ];
    }
}
