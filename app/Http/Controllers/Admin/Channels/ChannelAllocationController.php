<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Channels\ChannelStockCalculator;
use App\Channels\StockAllocator;
use App\Http\Controllers\Controller;
use App\Http\Middleware\NextFrontendResponses;
use App\Models\AppSetting;
use App\Models\ChannelAccount;
use App\Models\ChannelStockAllocation;
use App\Models\Product;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Alokasi stok per toko: jatah bawaan tiap toko, jatah per SKU, aturan
 * sisa, dan pratinjau pembagian satu SKU. Tidak ada stok cadangan khusus.
 */
class ChannelAllocationController extends Controller implements HasMiddleware
{
    private const MAX_FIXED = 1000000000;

    public function __construct(
        private readonly StockAllocator $allocator,
        private readonly ChannelStockCalculator $calculator,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:channels.view', only: ['index']),
            new Middleware('can:channels.update', except: ['index']),
        ];
    }

    public function index(Request $request): View
    {
        $request->validate(['sku' => ['nullable', 'string', 'max:100']]);

        $preview = null;
        $previewProduct = null;

        if ($request->filled('sku')) {
            $previewProduct = Product::query()->where('sku', trim((string) $request->input('sku')))->first();
            $preview = $previewProduct ? $this->calculator->preview($previewProduct) : null;
        }

        $next = NextFrontendResponses::wantsNext($request)
            ? ['remainderLabels' => StockAllocator::remainderLabels()]
            : [];

        return view('admin.channels.allocations', $next + [
            'accounts' => ChannelAccount::query()->orderBy('name')->get(),
            'participants' => $this->allocator->participants(),
            'remainder' => $this->allocator->remainderRule(),
            'overrides' => ChannelStockAllocation::query()
                ->with(['product:id,sku,name', 'account:id,name,channel'])
                ->orderBy('channel_account_id')->orderBy('product_id')
                ->get(),
            'preview' => $preview,
            'previewProduct' => $previewProduct,
            'canUpdate' => (bool) $request->user()?->can('channels.update'),
        ]);
    }

    public function updateAccount(Request $request, ChannelAccount $account): RedirectResponse
    {
        [$mode, $value] = $this->validated($request);

        $account->forceFill(['stock_allocation_mode' => $mode, 'stock_allocation_value' => $value])->save();
        $this->allocator->repushAll();

        return back()->with('success', "Jatah {$account->name}: ".ChannelStockAllocation::describe($mode, $value).'.');
    }

    public function updateRemainder(Request $request): RedirectResponse
    {
        $data = $request->validate(['remainder' => ['required', Rule::in(StockAllocator::REMAINDERS)]]);

        AppSetting::put(StockAllocator::SETTING, $data['remainder']);
        $this->allocator->repushAll();

        return back()->with('success', 'Aturan sisa stok disimpan.');
    }

    public function storeOverride(Request $request): RedirectResponse
    {
        $request->validate([
            'channel_account_id' => ['required', 'integer', TenantRule::exists('channel_accounts')],
            'sku' => ['required', 'string', 'max:100'],
        ]);
        [$mode, $value] = $this->validated($request, required: true);

        $product = Product::query()->where('sku', trim((string) $request->input('sku')))->first();

        if ($product === null) {
            throw ValidationException::withMessages(['sku' => 'SKU tidak ditemukan.']);
        }

        if ($product->isBundle()) {
            throw ValidationException::withMessages(['sku' => 'Paket tidak diberi jatah sendiri: jumlahnya mengikuti jatah barang isinya.']);
        }

        ChannelStockAllocation::query()->updateOrCreate(
            ['channel_account_id' => $request->integer('channel_account_id'), 'product_id' => $product->id],
            ['mode' => $mode, 'value' => $value],
        );
        $this->allocator->repushAll();

        return back()->with('success', "Jatah {$product->sku} disimpan.");
    }

    public function destroyOverride(ChannelStockAllocation $allocation): RedirectResponse
    {
        $allocation->delete();
        $this->allocator->repushAll();

        return back()->with('success', 'Jatah SKU dihapus; toko kembali memakai jatah bawaannya.');
    }

    /** @return array{0: ?string, 1: ?int} */
    private function validated(Request $request, bool $required = false): array
    {
        $data = $request->validate([
            'mode' => [$required ? 'required' : 'nullable', Rule::in(ChannelStockAllocation::MODES)],
            'value' => ['nullable', 'required_with:mode', 'integer', 'min:0', 'max:'.self::MAX_FIXED],
        ]);

        $mode = $data['mode'] ?? null;

        if ($mode === null) {
            return [null, null];
        }

        if ($mode === ChannelStockAllocation::MODE_PERCENT && (int) $data['value'] > 100) {
            throw ValidationException::withMessages(['value' => 'Persen paling banyak 100.']);
        }

        return [$mode, (int) $data['value']];
    }
}
