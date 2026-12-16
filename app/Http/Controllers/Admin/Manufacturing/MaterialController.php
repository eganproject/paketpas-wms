<?php

namespace App\Http\Controllers\Admin\Manufacturing;

use App\Http\Controllers\Controller;
use App\Models\Material;
use App\Support\Listing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MaterialController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:materials.view', only: ['index', 'show']),
            new Middleware('can:materials.create', only: ['create', 'store']),
            new Middleware('can:materials.update', only: ['edit', 'update']),
            new Middleware('can:materials.delete', only: ['destroy']),
        ];
    }

    public function index(Request $request): View
    {
        $base = Material::query()
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('category'), fn ($query) => $query->where('category', $request->input('category')))
            ->when($request->input('status') === 'active', fn ($query) => $query->where('is_active', true))
            ->when($request->input('status') === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($request->input('status') === 'low', fn ($query) => $query->where('min_stock', '>', 0)->whereColumn('stock', '<=', 'min_stock'));

        $summary = [
            'count' => (clone $base)->count(),
            'stock_value' => round((float) (clone $base)->sum(\DB::raw('stock * cost')), 2),
            'low' => (clone $base)->where('min_stock', '>', 0)->whereColumn('stock', '<=', 'min_stock')->count(),
        ];

        $materials = $base
            ->orderBy('name')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'name' => 'name',
                'category' => 'category',
                'stock' => 'stock',
                'cost' => 'cost',
            ], ['name', 'asc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.materials.index', [
            'materials' => $materials,
            'summary' => $summary,
            'categories' => Material::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    public function create(): View
    {
        return view('admin.materials.create', $this->formData(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $material = Material::create($this->validated($request, null) + ['code' => $request->input('code') ?: Material::nextCode()]);

        return redirect()
            ->route('admin.materials.show', $material)
            ->with('success', "Bahan {$material->name} berhasil ditambahkan. Isi stok awal lewat Penyesuaian Bahan.");
    }

    public function show(Request $request, Material $material): View
    {
        return view('admin.materials.show', [
            'material' => $material,
            'movements' => $material->movements()->with('user:id,name')
                ->paginate(Listing::perPage($request))->withQueryString(),
        ]);
    }

    public function edit(Material $material): View
    {
        return view('admin.materials.edit', $this->formData($material));
    }

    public function update(Request $request, Material $material): RedirectResponse
    {
        $material->update($this->validated($request, $material));

        return redirect()
            ->route('admin.materials.show', $material)
            ->with('success', "Bahan {$material->name} berhasil diperbarui.");
    }

    public function destroy(Material $material): RedirectResponse
    {
        if ($material->movements()->exists() || \App\Models\BomItem::query()->where('material_id', $material->id)->exists()
            || \App\Models\PurchaseOrderItem::query()->where('material_id', $material->id)->exists()) {
            return back()->with('error', 'Bahan sudah punya riwayat stok, resep, atau PO. Nonaktifkan saja bila tidak dipakai lagi.');
        }

        $material->delete();

        return redirect()->route('admin.materials.index')->with('success', 'Bahan berhasil dihapus.');
    }

    /** @return array<string, mixed> */
    protected function formData(?Material $material): array
    {
        return [
            'material' => $material,
            'code' => $material?->code ?? Material::nextCode(),
            'units' => collect(Material::UNITS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'categories' => Material::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
        ];
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Material $material): array
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:50', Rule::unique('materials', 'code')
                ->where('tenant_id', \App\Tenancy\TenantContext::current()->require())
                ->ignore($material?->id)],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'unit' => ['required', 'string', 'max:20'],
            'min_stock' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ], [], [
            'code' => 'kode', 'name' => 'nama bahan', 'unit' => 'satuan', 'min_stock' => 'stok minimum',
        ]);

        // Satuan tidak boleh berubah setelah ada mutasi: saldo lama akan
        // terbaca dalam satuan yang salah.
        if ($material && $material->unit !== $data['unit'] && $material->movements()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'unit' => 'Satuan tidak bisa diganti karena bahan sudah punya riwayat stok.',
            ]);
        }

        $data['min_stock'] = (float) ($data['min_stock'] ?? 0);
        $data['is_active'] = $request->boolean('is_active', $material?->is_active ?? true);

        if (blank($data['code'] ?? null)) {
            unset($data['code']);
        }

        return $data;
    }
}
