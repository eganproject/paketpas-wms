<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShipmentOrder;
use App\Models\Warehouse;
use App\Services\OrderPlanner;
use App\Services\WarehouseAssigner;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ubah gudang pengirim pesanan secara manual (satu atau banyak sekaligus).
 * Gudang otomatis dipilih WarehouseAssigner saat pesanan masuk.
 */
class ShipmentOrderWarehouseController extends Controller implements HasMiddleware
{
    public function __construct(private readonly WarehouseAssigner $assigner) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:imports.create'),
            new Middleware('module:multi_warehouse'),
        ];
    }

    public function update(Request $request, ShipmentOrder $order, OrderPlanner $planner): RedirectResponse
    {
        $data = $request->validate(['warehouse_id' => Warehouse::rule(true)], [], ['warehouse_id' => 'gudang']);

        DB::transaction(fn () => $this->assigner->reassign($order, (int) $data['warehouse_id']));
        $planner->refresh(force: true);

        $name = Warehouse::query()->whereKey($data['warehouse_id'])->value('name');

        return back()->with('success', "Resi {$order->tracking_number} dikirim dari {$name}.");
    }

    public function bulk(Request $request, OrderPlanner $planner): RedirectResponse
    {
        $data = $request->validate([
            'warehouse_id' => Warehouse::rule(true),
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', TenantRule::exists('shipment_orders')],
        ], [], ['warehouse_id' => 'gudang', 'ids' => 'pesanan']);

        $moved = 0;
        $skipped = [];

        foreach (ShipmentOrder::query()->whereKey($data['ids'])->get() as $order) {
            try {
                DB::transaction(fn () => $this->assigner->reassign($order, (int) $data['warehouse_id']));
                $moved++;
            } catch (ValidationException) {
                $skipped[] = $order->tracking_number;
            }
        }

        $planner->refresh(force: true);
        $name = Warehouse::query()->whereKey($data['warehouse_id'])->value('name');
        $message = "{$moved} pesanan dikirim dari {$name}.";

        if ($skipped !== []) {
            $message .= ' Dilewati (sudah dikirim): '.implode(', ', array_slice($skipped, 0, 10)).(count($skipped) > 10 ? ', …' : '').'.';
        }

        return back()->with($moved > 0 ? 'success' : 'error', $message);
    }
}
