<?php

namespace App\Http\Controllers\Admin\Manufacturing;

use App\Http\Controllers\Controller;
use App\Inventory\MaterialStock;
use App\Models\Material;
use App\Models\MaterialAdjustment;
use App\Support\Listing;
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
            ->with('user:id,name')
            ->withCount('items')
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('reason'), fn ($query) => $query->where('reason', $request->input('reason')))
            ->latest('date')->latest('id')
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.material-adjustments.index', [
            'adjustments' => $adjustments,
            'reasons' => self::options(MaterialAdjustment::REASONS),
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.material-adjustments.create', [
            'code' => MaterialAdjustment::nextCode(),
            'reasons' => self::options(MaterialAdjustment::REASONS),
            'materials' => Material::query()->where('is_active', true)->orderBy('name')
                ->get(['id', 'code', 'name', 'unit', 'stock', 'cost']),
            'selected' => $request->integer('material') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['required', Rule::in(array_keys(MaterialAdjustment::REASONS))],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.material_id' => ['required', 'integer', 'distinct', Rule::exists('materials', 'id')->where('tenant_id', \App\Tenancy\TenantContext::current()->require())],
            'items.*.direction' => ['required', Rule::in(['in', 'out'])],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
        ], [
            'items.required' => 'Tambahkan minimal satu bahan.',
            'items.*.material_id.distinct' => 'Bahan yang sama dipilih dua kali.',
            'items.*.quantity.gt' => 'Jumlah harus lebih dari nol.',
        ], [
            'date' => 'tanggal', 'reason' => 'alasan', 'items.*.material_id' => 'bahan', 'items.*.quantity' => 'jumlah',
        ]);

        $needs = collect($data['items'])->where('direction', 'out')
            ->mapWithKeys(fn ($item) => [(int) $item['material_id'] => (float) $item['quantity']])->all();
        $this->stock->assertAvailable($needs);

        $adjustment = DB::transaction(function () use ($data) {
            $adjustment = MaterialAdjustment::create([
                'code' => MaterialAdjustment::nextCode(),
                'date' => $data['date'],
                'reason' => $data['reason'],
                'note' => $data['note'] ?? null,
                'user_id' => auth()->id(),
            ]);

            foreach ($data['items'] as $row) {
                $item = $adjustment->items()->create([
                    'material_id' => $row['material_id'],
                    'direction' => $row['direction'],
                    'quantity' => MaterialStock::round((float) $row['quantity']),
                    'unit_cost' => $row['direction'] === 'in' && isset($row['unit_cost']) && $row['unit_cost'] !== '' ? (float) $row['unit_cost'] : null,
                    'note' => $row['note'] ?? null,
                ]);

                $description = "Penyesuaian bahan {$adjustment->code} ({$adjustment->reasonLabel()})";

                $item->direction === 'in'
                    ? $this->stock->in($item->material_id, $item->quantity, $item->unit_cost, $adjustment, $description, $adjustment->date->toDateString())
                    : $this->stock->out($item->material_id, $item->quantity, $adjustment, $description, $adjustment->date->toDateString());
            }

            return $adjustment;
        });

        event(new \App\Events\InventoryDocumentPosted($adjustment));

        return redirect()
            ->route('admin.material-adjustments.show', $adjustment)
            ->with('success', "Penyesuaian bahan {$adjustment->code} tersimpan dan saldo sudah diperbarui.");
    }

    public function show(MaterialAdjustment $materialAdjustment): View
    {
        $materialAdjustment->load(['items.material:id,code,name,unit', 'user:id,name']);

        return view('admin.material-adjustments.show', [
            'adjustment' => $materialAdjustment,
            'movements' => $materialAdjustment->getMorphClass() ? \App\Models\MaterialMovement::query()
                ->where('reference_type', $materialAdjustment->getMorphClass())
                ->where('reference_id', $materialAdjustment->id)
                ->with('material:id,code,name,unit')->orderBy('id')->get() : collect(),
        ]);
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(array $map): array
    {
        return collect($map)->map(fn ($label, $value) => ['value' => (string) $value, 'label' => $label])->values()->all();
    }
}
