<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Channels\ChannelRegistry;
use App\Channels\Contracts\SupportsPricePush;
use App\Channels\Pricing\ChannelPriceCalculator;
use App\Channels\Pricing\PriceBook;
use App\Channels\Pricing\PriceQuote;
use App\Http\Controllers\Controller;
use App\Http\Middleware\NextFrontendResponses;
use App\Jobs\Channels\PushChannelPrices;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelPriceChange;
use App\Models\ChannelPriceOverride;
use App\Models\ChannelPriceRule;
use App\Models\Product;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Harga jual per toko marketplace: harga dasar per SKU, harga tetap per
 * toko, aturan markup per tingkat, saklar kirim harga, pratinjau apa yang
 * akan dikirim, dan riwayat perubahan. HPP dan batas bawah hanya tampil
 * bagi izin prices.view_cost.
 */
class ChannelPriceController extends Controller implements HasMiddleware
{
    public const FILTERS = ['send', 'held', 'unpriced'];

    private const MAX_PRICE = 9999999999;

    public function __construct(
        private readonly ChannelPriceCalculator $calculator,
        private readonly PriceBook $book,
        private readonly ChannelRegistry $registry,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:prices.view', only: ['index']),
            new Middleware('can:prices.update', except: ['index']),
        ];
    }

    public function index(Request $request): View
    {
        $request->validate([
            'account' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
            'filter' => ['nullable', Rule::in(self::FILTERS)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $accounts = ChannelAccount::query()->orderBy('name')->get();
        $account = $request->filled('account')
            ? $accounts->firstWhere('id', $request->integer('account'))
            : $accounts->first();

        $rules = ChannelPriceRule::query()->get()->keyBy('scope_key');
        $data = [
            'accounts' => $accounts,
            'account' => $account,
            'defaultRule' => $rules[ChannelPriceRule::SCOPE_DEFAULT] ?? null,
            'channelRule' => $account ? ($rules[ChannelPriceRule::channelKey($account->channel)] ?? null) : null,
            'accountRule' => $account ? ($rules[ChannelPriceRule::accountKey($account)] ?? null) : null,
            'canViewCost' => (bool) $request->user()?->can('prices.view_cost'),
            'canUpdate' => (bool) $request->user()?->can('prices.update'),
            'syncEnabled' => (bool) config('channels.sync_enabled'),
            'products' => null,
            'quotes' => [],
            'overrides' => collect(),
            'listingsByProduct' => collect(),
            'preview' => collect(),
            'stats' => ['products' => 0, 'send' => 0, 'held' => 0, 'unpriced' => 0],
            'supportsPush' => false,
            'changes' => collect(),
        ];

        if ($account === null) {
            return view('admin.channels.prices', $data);
        }

        $listings = ChannelListing::query()
            ->where('channel_account_id', $account->id)
            ->mapped()
            ->live()
            ->orderBy('title')
            ->get();
        $listingsByProduct = $listings->groupBy('product_id');
        $quotes = $this->calculator->forProducts($account, $listingsByProduct->keys()->map(fn ($id) => (int) $id)->all());

        // Pratinjau: listing yang akan dikirim pada kiriman berikutnya.
        $preview = $listings
            ->filter(fn (ChannelListing $l) => ($q = $quotes[$l->product_id] ?? null) && $q->sendable()
                && PushChannelPrices::changed($l->price_pushed, $q->price))
            ->values();
        $heldProducts = collect($quotes)->filter(fn (PriceQuote $q) => in_array($q->status, [PriceQuote::BELOW_FLOOR, PriceQuote::NO_COST], true))->keys();
        $sendProducts = $preview->pluck('product_id')->unique();
        $unpricedProducts = collect($quotes)->filter(fn (PriceQuote $q) => $q->status === PriceQuote::NO_PRICE)->keys();

        $productIds = match ($request->input('filter')) {
            'send' => $sendProducts,
            'held' => $heldProducts,
            'unpriced' => $unpricedProducts,
            default => collect(array_keys($quotes)),
        };

        $query = Product::query()
            ->whereKey($productIds->all())
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->trim()->value();
                $q->where(fn ($q) => $q->whereLike('sku', "%{$term}%")->orWhereLike('name', "%{$term}%"));
            })
            ->orderBy('sku');

        $products = $query->paginate(Listing::perPage($request, 50))->withQueryString();

        return view('admin.channels.prices', array_merge($data, [
            'products' => $products,
            // Tampilan Next.js: PriceQuote membawa HPP dan batas bawah, jadi
            // dikirim versi yang sudah disaring (sama dengan kolom Blade).
            'quotes' => NextFrontendResponses::wantsNext($request)
                ? $this->quotesForNext($quotes, $listingsByProduct, $data['canViewCost'])
                : $quotes,
            'overrides' => ChannelPriceOverride::query()
                ->where('channel_account_id', $account->id)
                ->whereIn('product_id', $products->getCollection()->modelKeys())
                ->pluck('price', 'product_id'),
            'listingsByProduct' => $listingsByProduct,
            'preview' => $preview,
            'stats' => [
                'products' => count($quotes),
                'send' => $preview->count(),
                'held' => $heldProducts->count(),
                'unpriced' => $unpricedProducts->count(),
            ],
            'supportsPush' => $this->registry->has($account->channel) && $this->registry->for($account->channel) instanceof SupportsPricePush,
            'changes' => ChannelPriceChange::query()
                ->with(['user:id,name', 'product:id,sku', 'account:id,name'])
                ->where(fn ($q) => $q->where('channel_account_id', $account->id)->orWhereNull('channel_account_id'))
                ->where(fn ($q) => $q->whereNull('scope_key')
                    ->orWhereIn('scope_key', [ChannelPriceRule::SCOPE_DEFAULT, ChannelPriceRule::channelKey($account->channel), ChannelPriceRule::accountKey($account)]))
                ->latest('id')
                ->limit(30)
                ->get(),
        ]));
    }

    /** Harga dasar per SKU (berlaku untuk semua toko). */
    public function updateBase(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
            'base' => ['required', 'array', 'max:500'],
            'base.*' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_PRICE],
        ], [], ['base.*' => 'harga dasar']);

        $changed = $this->book->setBasePrices($this->prices($data['base']), $request->user());

        return $this->backWithFloorWarning($request, "{$changed} harga dasar diubah.");
    }

    /** Harga tetap per SKU untuk satu toko (kosong = ikut aturan). */
    public function updateOverrides(Request $request, ChannelAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'override' => ['required', 'array', 'max:500'],
            'override.*' => ['nullable', 'numeric', 'gt:0', 'max:'.self::MAX_PRICE],
        ], [], ['override.*' => 'harga tetap']);

        $changed = $this->book->setOverrides($account, $this->prices($data['override']), $request->user());

        return $this->backWithFloorWarning($request, "{$changed} harga tetap toko {$account->name} diubah.", $account);
    }

    /** Simpan aturan satu tingkat: bawaan, satu channel, atau satu toko. */
    public function updateRule(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'string', 'max:60', 'regex:/^(default|channel:[a-z_]{1,30}|account:\d{1,18})$/'],
            'markup_percent' => ['required', 'numeric', 'min:-90', 'max:1000'],
            'markup_amount' => ['required', 'numeric', 'min:-'.self::MAX_PRICE, 'max:'.self::MAX_PRICE],
            'rounding_step' => ['required', 'integer', 'min:0', 'max:1000000'],
            'rounding_mode' => ['required', Rule::in(ChannelPriceRule::ROUNDING_MODES)],
            'min_margin_percent' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ], [], [
            'markup_percent' => 'markup %',
            'markup_amount' => 'markup nominal',
            'rounding_step' => 'kelipatan pembulatan',
            'min_margin_percent' => 'margin minimum',
        ]);

        $this->assertScope($data['scope']);
        $this->book->saveRule($data['scope'], $data, $request->user());

        return $this->backWithFloorWarning($request, 'Aturan harga disimpan.');
    }

    public function destroyRule(Request $request): RedirectResponse
    {
        $scope = $request->validate([
            'scope' => ['required', 'string', 'max:60', 'regex:/^(default|channel:[a-z_]{1,30}|account:\d{1,18})$/'],
        ])['scope'];

        $this->assertScope($scope);
        $this->book->deleteRule($scope, $request->user());

        return $this->backWithFloorWarning($request, 'Aturan harga dihapus; tingkat di atasnya kembali berlaku.');
    }

    /**
     * Saklar kirim harga toko. Menyalakan butuh izin mengatur toko dan
     * konfirmasi: harga di toko akan diganti harga dari Paketpas.
     */
    public function updatePush(Request $request, ChannelAccount $account): RedirectResponse
    {
        abort_unless($request->user()?->can('channels.update'), 403);

        $data = $request->validate([
            'price_push_enabled' => ['required', 'boolean'],
            'confirm_price_push' => ['nullable', 'boolean'],
        ]);

        $turningOn = (bool) $data['price_push_enabled'] && ! $account->price_push_enabled;

        if ($turningOn && ! $request->boolean('confirm_price_push')) {
            throw ValidationException::withMessages([
                'confirm_price_push' => 'Centang konfirmasi bahwa harga di toko boleh diganti harga dari Paketpas dan aplikasi lain sudah berhenti mengubah harga.',
            ]);
        }

        if ($turningOn && ! ($this->registry->has($account->channel) && $this->registry->for($account->channel) instanceof SupportsPricePush)) {
            throw ValidationException::withMessages(['price_push_enabled' => 'Marketplace toko ini belum mendukung kirim harga.']);
        }

        if ($turningOn && ! $account->isUsable()) {
            throw ValidationException::withMessages(['price_push_enabled' => 'Toko harus aktif dan terhubung sebelum kirim harga dinyalakan.']);
        }

        $this->book->setPricePush($account, (bool) $data['price_push_enabled'], $request->user());

        return back()->with('success', $account->price_push_enabled
            ? "Kirim harga ke {$account->name} dinyalakan."
            : "Kirim harga ke {$account->name} dimatikan.");
    }

    /**
     * Untuk tampilan Next.js view Blade tetap dirender (jembatan JSON membaca
     * datanya sesudahnya), jadi Blade tetap mendapat PriceQuote lewat
     * ArrayAccess, sedangkan JSON hanya berisi versi yang sudah disaring.
     *
     * @param  array<int, PriceQuote>  $quotes
     */
    private function quotesForNext(array $quotes, \Illuminate\Support\Collection $listingsByProduct, bool $canViewCost): \ArrayAccess&\JsonSerializable
    {
        $visible = $this->visibleQuotes($quotes, $listingsByProduct, $canViewCost);

        return new class($quotes, $visible) implements \ArrayAccess, \JsonSerializable
        {
            /**
             * @param  array<int, PriceQuote>  $quotes
             * @param  array<int, array<string, mixed>>  $visible
             */
            public function __construct(private readonly array $quotes, private readonly array $visible) {}

            public function offsetExists(mixed $offset): bool
            {
                return isset($this->quotes[$offset]);
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $this->quotes[$offset];
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                throw new \LogicException('Harga hanya untuk dibaca.');
            }

            public function offsetUnset(mixed $offset): void
            {
                throw new \LogicException('Harga hanya untuk dibaca.');
            }

            public function jsonSerialize(): array
            {
                return $this->visible;
            }
        };
    }

    /**
     * Harga per SKU untuk tampilan Next.js: status, sumber harga, dan apakah
     * akan dikirim. HPP dan batas bawah hanya untuk prices.view_cost.
     *
     * @param  array<int, PriceQuote>  $quotes
     * @return array<int, array<string, mixed>>
     */
    private function visibleQuotes(array $quotes, \Illuminate\Support\Collection $listingsByProduct, bool $canViewCost): array
    {
        $out = [];

        foreach ($quotes as $productId => $quote) {
            $listings = $listingsByProduct[$productId] ?? collect();
            $row = [
                'status' => $quote->status,
                'price' => $quote->price,
                'source_label' => match (true) {
                    $quote->source === PriceQuote::SOURCE_OVERRIDE => 'harga tetap',
                    $quote->ruleScope === 'default' => 'aturan bawaan',
                    str_starts_with((string) $quote->ruleScope, 'channel:') => 'aturan channel',
                    str_starts_with((string) $quote->ruleScope, 'account:') => 'aturan toko',
                    default => 'harga dasar',
                },
                'message' => $quote->message(),
                'sendable' => $quote->sendable(),
                'pending' => $quote->sendable()
                    && $listings->contains(fn (ChannelListing $l) => PushChannelPrices::changed($l->price_pushed, $quote->price)),
            ];

            if ($canViewCost) {
                $row['cost'] = $quote->cost;
                $row['floor'] = $quote->floor;
            }

            $out[$productId] = $row;
        }

        return $out;
    }

    /** Tingkat channel harus channel yang terdaftar; tingkat toko harus toko milik tenant ini. */
    private function assertScope(string $scope): void
    {
        if (str_starts_with($scope, 'channel:') && ! $this->registry->has(substr($scope, 8))) {
            throw ValidationException::withMessages(['scope' => 'Channel tidak dikenal.']);
        }

        if (str_starts_with($scope, 'account:')) {
            ChannelAccount::query()->findOrFail((int) substr($scope, 8));
        }
    }

    /**
     * @param  array<int|string, mixed>  $input
     * @return array<int, float|null>
     */
    private function prices(array $input): array
    {
        $prices = [];

        foreach ($input as $productId => $value) {
            if (ctype_digit((string) $productId)) {
                $prices[(int) $productId] = $value === null || $value === '' ? null : round((float) $value, 2);
            }
        }

        return $prices;
    }

    /** Kembali, dengan peringatan bila ada harga toko yang kini ditahan batas bawah. */
    private function backWithFloorWarning(Request $request, string $message, ?ChannelAccount $account = null): RedirectResponse
    {
        $account ??= $request->filled('account') ? ChannelAccount::query()->find($request->integer('account')) : null;
        $redirect = back()->with('success', $message);

        if ($account === null) {
            return $redirect;
        }

        $productIds = ChannelListing::query()->where('channel_account_id', $account->id)->mapped()->live()
            ->distinct()->pluck('product_id')->map(fn ($id) => (int) $id)->all();
        $held = collect($this->calculator->forProducts($account, $productIds))
            ->filter(fn (PriceQuote $q) => $q->status === PriceQuote::BELOW_FLOOR)
            ->count();

        return $held > 0
            ? $redirect->with('error', "{$held} SKU di {$account->name} di bawah batas bawah (HPP + margin minimum); harganya tidak akan dikirim.")
            : $redirect;
    }
}
