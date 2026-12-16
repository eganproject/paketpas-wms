<?php

namespace App\Http\Controllers\Admin\Manufacturing;

use App\Events\InventoryDocumentPosted;
use App\Http\Controllers\Controller;
use App\Inventory\MaterialStock;
use App\Models\Material;
use App\Models\MaterialAdjustment;
use App\Models\MaterialMovement;
use App\Models\MaterialWarehouseStock;
use App\Models\Warehouse;
use App\Support\DateRange;
use App\Support\Listing;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MaterialAdjustmentController extends Controller implements HasMiddleware
{
    public function __construct(protected MaterialStock $stock) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:material-adjustments.view', only: ['index', 'show']),
            new Middleware('can:material-adjustments.create', only: ['create', 'store']),
        ];
    }

    public function index(Request $request): View
    {
        $adjustments = MaterialAdjustment::query()
            ->with(['user:id,name', 'warehouse:id,name', 'toWarehouse:id,name'])
            ->withCount('items')
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('reason'), fn ($query) => $query->where('reason', $request->input('reason')))
            ->tap(fn ($query) => DateRange::constrain($query, 'date', $request->input('from'), $request->input('to')))
            ->when($request->filled('warehouse'), fn ($query) => $query->where(fn ($q) => $q->where('warehouse_id', $request->integer('warehouse'))
                ->orWhere('to_warehouse_id', $request->integer('warehouse'))))
            ->latest('date')->latest('id')
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.material-adjustments.index', [
            'adjustments' => $adjustments,
            'reasons' => $this->reasons(),
            'warehouses' => Warehouse::options(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.material-adjustments.create', [
            'code' => MaterialAdjustment::nextCode(),
            'reasons' => $this->reasons(),
            'materials' => $materials = Material::query()->where('is_active', true)->orderBy('name')
                ->get(['id', 'code', 'name', 'unit', 'stock', 'cost']),
            'warehouses' => Warehouse::options(),
            // material_id => warehouse_id => saldo, untuk menampilkan stok gudang terpilih.
            'warehouse_stocks' => MaterialWarehouseStock::breakdown($materials->pluck('id')),
            'selected' => $request->integer('material') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['required', Rule::in(array_keys(MaterialAdjustment::REASONS))],
            'warehouse_id' => Warehouse::rule(),
            'to_warehouse_id' => ['nullable', 'required_if:reason,'.MaterialAdjustment::REASON_TRANSFER, ...array_slice(Warehouse::rule(), 1), 'different:warehouse_id'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.material_id' => ['required', 'integer', 'distinct', Rule::exists('materials', 'id')->where('tenant_id', TenantContext::current()->require())],
            'items.*.direction' => ['nullable', 'required_unless:reason,'.MaterialAdjustment::REASON_TRANSFER, Rule::in(['in', 'out'])],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
        ], [
            'items.required' => 'Tambahkan minimal satu bahan.',
            'items.*.material_id.distinct' => 'Bahan yang sama dipilih dua kali.',
            'items.*.quantity.gt' => 'Jumlah harus lebih dari nol.',
            'to_warehouse_id.required_if' => 'Pilih gudang tujuan.',
            'to_warehouse_id.different' => 'Gudang tujuan harus berbeda dari gudang asal.',
        ], [
            'date' => 'tanggal', 'reason' => 'alasan', 'warehouse_id' => 'gudang', 'to_warehouse_id' => 'gudang tujuan', 'items.*.material_id' => 'bahan', 'items.*.quantity' => 'jumlah',
        ]);

        $transfer = $data['reason'] === MaterialAdjustment::REASON_TRANSFER;
        $warehouseId = (int) ($data['warehouse_id'] ?? 0) ?: Warehouse::defaultId();

        if ($transfer && (int) $data['to_warehouse_id'] === $warehouseId) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang tujuan harus berbeda dari gudang asal.']);
        }

        if ($transfer) {
            // Pindah gudang: semua baris keluar dari gudang asal dan masuk ke tujuan.
            $data['items'] = collect($data['items'])->map(fn ($row) => ['direction' => 'out', 'unit_cost' => null] + $row)->all();
        }

        $needs = collect($data['items'])->where('direction', 'out')
            ->mapWithKeys(fn ($item) => [(int) $item['material_id'] => (float) $item['quantity']])->all();
        $this->stock->assertAvailable($needs, 'items', $warehouseId);

        $adjustment = DB::transaction(function () use ($data, $transfer, $warehouseId) {
            $adjustment = MaterialAdjustment::create([
                'code' => MaterialAdjustment::nextCode(),
                'date' => $data['date'],
                'reason' => $data['reason'],
                'warehouse_id' => $warehouseId,
                'to_warehouse_id' => $transfer ? (int) $data['to_warehouse_id'] : null,
                'note' => $data['note'] ?? null,
                'user_id' => auth()->id(),
            ]);
            $adjustment->load('warehouse:id,name', 'toWarehouse:id,name');

            foreach ($data['items'] as $row) {
                $item = $adjustment->items()->create([
                    'material_id' => $row['material_id'],
                    'direction' => $transfer ? 'out' : $row['direction'],
                    'quantity' => MaterialStock::round((float) $row['quantity']),
                    'unit_cost' => ! $transfer && $row['direction'] === 'in' && isset($row['unit_cost']) && $row['unit_cost'] !== '' ? (float) $row['unit_cost'] : null,
                    'note' => $row['note'] ?? null,
                ]);
                $date = $adjustment->date->toDateString();

                if ($transfer) {
                    $out = $this->stock->out($item->material_id, $item->quantity, $adjustment, "Pindah bahan {$adjustment->code} ke {$adjustment->toWarehouse->name}", $date);
                    // Masuk dengan harga keluarnya: rata-rata tidak berubah.
                    $this->stock->in($item->material_id, $item->quantity, $out->unit_cost, $adjustment, "Pindah bahan {$adjustment->code} dari {$adjustment->warehouse->name}", $date, (int) $adjustment->to_warehouse_id);

                    continue;
                }

                $description = "Penyesuaian bahan {$adjustment->code} ({$adjustment->reasonLabel()})";

                $item->direction === 'in'
                    ? $this->stock->in($item->material_id, $item->quantity, $item->unit_cost, $adjustment, $description, $date)
                    : $this->stock->out($item->material_id, $item->quantity, $adjustment, $description, $date);
            }

            return $adjustment;
        });

        event(new InventoryDocumentPosted($adjustment));

        return redirect()
            ->route('admin.material-adjustments.show', $adjustment)
            ->with('success', "Penyesuaian bahan {$adjustment->code} tersimpan dan saldo sudah diperbarui.");
    }

    public function show(MaterialAdjustment $materialAdjustment): View
    {
        $materialAdjustment->load(['items.material:id,code,name,unit', 'user:id,name', 'warehouse:id,name', 'toWarehouse:id,name']);

        return view('admin.material-adjustments.show', [
            'adjustment' => $materialAdjustment,
            'movements' => $materialAdjustment->getMorphClass() ? MaterialMovement::query()
                ->where('reference_type', $materialAdjustment->getMorphClass())
                ->where('reference_id', $materialAdjustment->id)
                ->with('material:id,code,name,unit', 'warehouse:id,name')->orderBy('id')->get() : collect(),
        ]);
    }

    /** Alasan; "Pindah gudang" hanya bila ada lebih dari satu gudang. */
    protected function reasons(): array
    {
        return self::options(Warehouse::isMulti()
            ? MaterialAdjustment::REASONS
            : array_diff_key(MaterialAdjustment::REASONS, [MaterialAdjustment::REASON_TRANSFER => true]));
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(array $map): array
    {
        return collect($map)->map(fn ($label, $value) => ['value' => (string) $value, 'label' => $label])->values()->all();
    }
}
