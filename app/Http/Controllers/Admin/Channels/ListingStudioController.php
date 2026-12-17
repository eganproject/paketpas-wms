<?php

namespace App\Http\Controllers\Admin\Channels;

use App\Channels\Data\ProductDraft;
use App\Channels\Exceptions\ChannelException;
use App\Channels\Exceptions\ChannelRateLimited;
use App\Channels\Listings\CategoryCatalog;
use App\Channels\Listings\DraftComposer;
use App\Channels\Listings\DraftFactory;
use App\Channels\SecretRedactor;
use App\Http\Controllers\Controller;
use App\Jobs\Channels\ProcessListingCopyBatch;
use App\Models\ChannelAccount;
use App\Models\ListingCategoryMap;
use App\Models\ListingCopyBatch;
use App\Models\ListingCopyItem;
use App\Models\ListingPublication;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Salin & Terbitkan Produk (modul listing_studio). Lihat docs/SALIN-PRODUK.md.
 *
 *  - index      riwayat kiriman + daftar toko
 *  - sources    produk sumber (Paketpas atau katalog toko yang sudah ditarik)
 *  - prepare    pratinjau per produk per toko tujuan + kategori yang perlu dipetakan
 *  - categories / attributes / saveMap   pemetaan kategori & atribut tujuan
 *  - store      buat kiriman (satu per toko tujuan) dan antrekan
 *  - show / retry   log hasil per produk, ulangi yang gagal
 *  - updates / storeUpdates   perbarui produk toko dari perubahan data barang
 */
class ListingStudioController extends Controller implements HasMiddleware
{
    /** Produk per panggilan pratinjau (produk toko sumber dibaca dari marketplace). */
    public const PREPARE_CHUNK = 10;

    public const OVERRIDE_RULES = [
        'title' => ['nullable', 'string', 'max:255'],
        'description' => ['nullable', 'string', 'max:10000'],
        'weight_grams' => ['nullable', 'integer', 'min:1', 'max:300000'],
        'length_cm' => ['nullable', 'integer', 'min:1', 'max:1000'],
        'width_cm' => ['nullable', 'integer', 'min:1', 'max:1000'],
        'height_cm' => ['nullable', 'integer', 'min:1', 'max:1000'],
    ];

    public function __construct(
        private readonly CategoryCatalog $catalog,
        private readonly DraftFactory $drafts,
        private readonly DraftComposer $composer,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:listing-studio.view'),
            new Middleware('can:listing-studio.publish', only: ['prepare', 'saveMap', 'store', 'retry', 'storeUpdates']),
        ];
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(ListingCopyBatch::STATUS_LABELS))],
            'account' => ['nullable', 'integer'],
            'mode' => ['nullable', Rule::in([ListingCopyBatch::MODE_CREATE, ListingCopyBatch::MODE_UPDATE])],
        ]);

        $batches = ListingCopyBatch::query()
            ->with(['targetAccount:id,name,channel', 'sourceAccount:id,name,channel', 'creator:id,name'])
            ->when($filters['status'] ?? null, fn (Builder $q, $s) => $q->where('status', $s))
            ->when($filters['account'] ?? null, fn (Builder $q, $id) => $q->where('target_account_id', $id))
            ->when($filters['mode'] ?? null, fn (Builder $q, $m) => $q->where('mode', $m))
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.channels.studio', [
            'batches' => $batches,
            'accounts' => $this->accounts(),
            'stats' => [
                'running' => ListingCopyBatch::query()->where('status', '!=', ListingCopyBatch::STATUS_DONE)->count(),
                'published' => ListingPublication::query()->count(),
                'failed_30d' => ListingCopyItem::query()->where('status', ListingCopyItem::STATUS_FAILED)->where('updated_at', '>=', now()->subDays(30))->count(),
                'success_30d' => ListingCopyItem::query()->where('status', ListingCopyItem::STATUS_SUCCESS)->where('updated_at', '>=', now()->subDays(30))->count(),
            ],
            'statusLabels' => ListingCopyBatch::STATUS_LABELS,
            'maxItems' => (int) config('channels.listing_studio.max_items', 200),
            'prepareChunk' => self::PREPARE_CHUNK,
            'canPublish' => (bool) $request->user()?->can('listing-studio.publish'),
        ]);
    }

    public function sources(Request $request): View
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:20'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $sources = $data['source'] === ListingCopyBatch::SOURCE_PAKETPAS
            ? $this->drafts->paketpasSources($data['search'] ?? null)
            : $this->drafts->accountSources($this->sourceAccount($data['source']), $data['search'] ?? null);

        return view('admin.channels.studio-sources', ['sources' => $sources]);
    }

    public function prepare(Request $request): View
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:20'],
            'targets' => ['required', 'array', 'min:1', 'max:10'],
            'targets.*' => ['integer'],
            'refs' => ['required', 'array', 'min:1', 'max:'.self::PREPARE_CHUNK],
            'refs.*' => ['string', 'max:100'],
            'options' => ['nullable', 'array'],
            'overrides' => ['nullable', 'array'],
        ]);

        $source = $data['source'] === ListingCopyBatch::SOURCE_PAKETPAS ? null : $this->sourceAccount($data['source']);
        $targets = $this->targetAccounts($data['targets'], $source);
        $options = $this->options($data['options'] ?? []);
        $rows = [];
        $categories = [];
        $waiting = [];

        foreach ($data['refs'] as $ref) {
            try {
                $draft = $this->drafts->make($ref, $source);
            } catch (ChannelRateLimited $e) {
                // Jatah panggilan ke toko sumber habis: layar mencoba lagi sebentar lagi.
                $waiting[] = $ref;

                continue;
            } catch (ChannelException $e) {
                $rows[] = ['ref' => $ref, 'target_account_id' => null, 'title' => $this->drafts->label($ref, $source),
                    'error' => SecretRedactor::message($e->getMessage(), $source, 300)];

                continue;
            } catch (ModelNotFoundException) {
                $rows[] = ['ref' => $ref, 'target_account_id' => null, 'title' => $ref, 'error' => 'Produk sumber tidak ditemukan.'];

                continue;
            }

            $overrides = $this->cleanOverrides($data['overrides'][$ref] ?? []);
            $key = DraftComposer::sourceKey($draft);

            foreach ($targets as $target) {
                $composed = $this->composer->compose($draft, $target, $options, $overrides, $source === null);
                $mapKey = $key.'|'.$target->channel;
                $categories[$mapKey] ??= [
                    'source_key' => $key,
                    'source_label' => $draft->categoryLabel ?: 'Tanpa kategori',
                    'channel' => $target->channel,
                    'account_id' => $target->id,
                    'count' => 0,
                    'same_channel' => str_starts_with($key, $target->channel.':'),
                ];
                $categories[$mapKey]['count']++;
                $rows[] = $this->previewRow($ref, $draft, $target, $composed);
            }
        }

        $maps = ListingCategoryMap::query()
            ->whereIn('source_key', collect($categories)->pluck('source_key')->unique())
            ->get()
            ->keyBy(fn ($m) => $m->source_key.'|'.$m->target_channel);

        return view('admin.channels.studio-prepare', [
            'rows' => $rows,
            'categories' => collect($categories)->map(fn ($c, $k) => $c + [
                'map' => $maps->has($k) ? $maps[$k]->only(['target_category_id', 'target_category_name', 'attributes']) : null,
            ])->values(),
            'waiting' => $waiting,
        ]);
    }

    public function categories(Request $request): View
    {
        $data = $request->validate([
            'account' => ['required', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $account = ChannelAccount::query()->findOrFail($data['account']);

        try {
            $found = $this->catalog->search($account, (string) ($data['q'] ?? ''));
        } catch (ChannelException $e) {
            throw ValidationException::withMessages(['q' => 'Kategori toko belum bisa dibaca: '.SecretRedactor::message($e->getMessage(), $account, 200)]);
        }

        return view('admin.channels.studio-categories', ['categories' => $found]);
    }

    public function attributes(Request $request): View
    {
        $data = $request->validate([
            'account' => ['required', 'integer'],
            'category' => ['required', 'string', 'max:50'],
        ]);
        $account = ChannelAccount::query()->findOrFail($data['account']);

        try {
            $attributes = $this->catalog->attributes($account, $data['category']);
        } catch (ChannelException $e) {
            throw ValidationException::withMessages(['category' => 'Atribut kategori belum bisa dibaca: '.SecretRedactor::message($e->getMessage(), $account, 200)]);
        }

        return view('admin.channels.studio-attributes', ['attributes' => $attributes]);
    }

    public function saveMap(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'source_key' => ['required', 'string', 'max:191'],
            'source_label' => ['nullable', 'string', 'max:255'],
            'account' => ['required', 'integer'],
            'target_category_id' => ['required', 'string', 'max:50'],
            'attributes' => ['nullable', 'array', 'max:100'],
            'attributes.*.id' => ['required', 'string', 'max:50'],
            'attributes.*.name' => ['nullable', 'string', 'max:255'],
            'attributes.*.values' => ['nullable', 'array', 'max:30'],
            'attributes.*.values.*.id' => ['nullable', 'string', 'max:50'],
            'attributes.*.values.*.name' => ['required', 'string', 'max:255'],
        ]);
        $account = ChannelAccount::query()->findOrFail($data['account']);

        try {
            if (! $this->catalog->isLeaf($account, $data['target_category_id'])) {
                throw ValidationException::withMessages(['target_category_id' => 'Pilih kategori paling bawah (tanpa sub-kategori).']);
            }

            $name = $this->catalog->path($account, $data['target_category_id']);
        } catch (ChannelException $e) {
            throw ValidationException::withMessages(['target_category_id' => 'Kategori toko belum bisa dibaca: '.SecretRedactor::message($e->getMessage(), $account, 200)]);
        }

        $attributes = collect($data['attributes'] ?? [])
            ->map(fn ($a) => [
                'id' => (string) $a['id'],
                'name' => (string) ($a['name'] ?? ''),
                'values' => array_values(array_map(fn ($v) => array_filter([
                    'id' => filled($v['id'] ?? null) ? (string) $v['id'] : null,
                    'name' => trim((string) $v['name']),
                ], fn ($x) => $x !== null), array_filter($a['values'] ?? [], fn ($v) => trim((string) ($v['name'] ?? '')) !== ''))),
            ])
            ->filter(fn ($a) => $a['values'] !== [])
            ->values()
            ->all();

        ListingCategoryMap::query()->updateOrCreate(
            ['source_key' => $data['source_key'], 'target_channel' => $account->channel],
            [
                'source_label' => $data['source_label'] ?? null,
                'target_category_id' => $data['target_category_id'],
                'target_category_name' => $name,
                'attributes' => $attributes,
                'updated_by' => $request->user()?->id,
            ],
        );

        return back()->with('success', 'Pemetaan kategori disimpan.');
    }

    public function store(Request $request): RedirectResponse
    {
        $max = (int) config('channels.listing_studio.max_items', 200);
        $data = $request->validate([
            'source' => ['required', 'string', 'max:20'],
            'targets' => ['required', 'array', 'min:1', 'max:10'],
            'targets.*' => ['integer'],
            'refs' => ['required', 'array', 'min:1', 'max:'.$max],
            'refs.*' => ['string', 'max:100', 'regex:/^(group|product|listing):[\w\-.]+$/'],
            'options' => ['nullable', 'array'],
            'overrides' => ['nullable', 'array'],
        ], [
            'refs.max' => "Paling banyak {$max} produk per kiriman.",
        ]);

        $fromPaketpas = $data['source'] === ListingCopyBatch::SOURCE_PAKETPAS;
        $source = $fromPaketpas ? null : $this->sourceAccount($data['source']);
        $targets = $this->targetAccounts($data['targets'], $source);
        $refs = array_values(array_unique($data['refs']));

        if ($fromPaketpas !== collect($refs)->every(fn ($ref) => ! str_starts_with($ref, 'listing:'))) {
            throw ValidationException::withMessages(['refs' => 'Produk yang dipilih tidak cocok dengan sumbernya.']);
        }

        $options = $this->options($data['options'] ?? []);
        $tenantId = (int) TenantContext::current()->id();
        $batches = [];

        DB::transaction(function () use ($targets, $refs, $source, $fromPaketpas, $options, $data, $request, &$batches) {
            foreach ($targets as $target) {
                $batch = ListingCopyBatch::query()->create([
                    'mode' => ListingCopyBatch::MODE_CREATE,
                    'source_type' => $fromPaketpas ? ListingCopyBatch::SOURCE_PAKETPAS : ListingCopyBatch::SOURCE_ACCOUNT,
                    'source_account_id' => $source?->id,
                    'target_account_id' => $target->id,
                    'options' => $options,
                    'status' => ListingCopyBatch::STATUS_QUEUED,
                    'total' => count($refs),
                    'created_by' => $request->user()?->id,
                ]);

                foreach ($refs as $ref) {
                    $batch->items()->create([
                        'source_ref' => $ref,
                        'source_label' => mb_substr($this->drafts->label($ref, $source), 0, 255),
                        'overrides' => $this->cleanOverrides($data['overrides'][$ref] ?? []) ?: null,
                        'status' => ListingCopyItem::STATUS_PENDING,
                    ]);
                }

                $batches[] = $batch;
            }
        });

        foreach ($batches as $batch) {
            ProcessListingCopyBatch::dispatch($tenantId, (int) $batch->target_account_id, (int) $batch->id)->afterCommit();
        }

        $count = count($refs);

        return redirect()->route('admin.channels.studio.index', ['tab' => 'riwayat'])
            ->with('success', "{$count} produk masuk antrean ke ".count($batches).' toko. Hasil per produk tampil di Riwayat.');
    }

    public function show(Request $request, ListingCopyBatch $batch): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(ListingCopyItem::STATUS_LABELS))],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $batch->load(['targetAccount:id,name,channel', 'sourceAccount:id,name,channel', 'creator:id,name']);

        $items = $batch->items()
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->whereLike('source_label', "%{$s}%")->orWhereLike('source_ref', "%{$s}%")))
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        return view('admin.channels.studio-batch', [
            'batch' => $batch,
            'items' => $items,
            'statusLabels' => ListingCopyItem::STATUS_LABELS,
            'canPublish' => (bool) $request->user()?->can('listing-studio.publish'),
        ]);
    }

    public function retry(ListingCopyBatch $batch): RedirectResponse
    {
        $count = $batch->items()->where('status', ListingCopyItem::STATUS_FAILED)->update([
            'status' => ListingCopyItem::STATUS_PENDING,
            'message' => null,
            'updated_at' => now(),
        ]);

        if ($count === 0) {
            return back()->with('error', 'Tidak ada produk gagal untuk diulang.');
        }

        $batch->forceFill(['status' => ListingCopyBatch::STATUS_RUNNING, 'finished_at' => null])->save();
        $batch->refreshCounts();
        ProcessListingCopyBatch::dispatch((int) $batch->tenant_id, (int) $batch->target_account_id, (int) $batch->id);

        return back()->with('success', "{$count} produk gagal diantrekan ulang.");
    }

    public function updates(Request $request): View
    {
        $filters = $request->validate([
            'account' => ['nullable', 'integer'],
            'changed' => ['nullable', Rule::in(['all', 'changed'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $onlyChanged = ($filters['changed'] ?? 'changed') === 'changed';

        $query = ListingPublication::query()
            ->with('account:id,name,channel')
            ->when($filters['account'] ?? null, fn ($q, $id) => $q->where('channel_account_id', $id))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->whereLike('title', "%{$s}%")->orWhere('external_product_id', $s)))
            ->orderByDesc('synced_at');

        // Isi master dihitung per sumber (murah: dari basis data). Daftar
        // "berubah" disaring di PHP, dibatasi 500 terbaru.
        $all = $query->limit(500)->get();
        $hashes = [];

        foreach ($all->pluck('source_ref')->unique() as $ref) {
            try {
                $draft = $this->drafts->make($ref);
                $hashes[$ref] = ['hash' => DraftFactory::contentHash($draft), 'title' => $draft->title, 'image' => $this->imageUrl($draft->images[0] ?? null)];
            } catch (\Throwable) {
                $hashes[$ref] = null;
            }
        }

        $rows = $all
            ->map(fn (ListingPublication $p) => [
                'id' => $p->id,
                'account' => $p->account?->only(['id', 'name', 'channel']),
                'external_product_id' => $p->external_product_id,
                'title' => $p->title,
                'master_title' => $hashes[$p->source_ref]['title'] ?? null,
                'image_url' => $hashes[$p->source_ref]['image'] ?? null,
                'source_ref' => $p->source_ref,
                'synced_at' => $p->synced_at?->toIso8601String(),
                'missing' => $hashes[$p->source_ref] === null,
                'changed' => $hashes[$p->source_ref] !== null && $hashes[$p->source_ref]['hash'] !== $p->content_hash,
            ])
            ->when($onlyChanged, fn (Collection $rows) => $rows->where('changed', true))
            ->values();

        return view('admin.channels.studio-updates', [
            'publications' => $rows,
            'changedCount' => $rows->where('changed', true)->count(),
            'accounts' => $this->accounts(),
        ]);
    }

    public function storeUpdates(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'publications' => ['required', 'array', 'min:1', 'max:200'],
            'publications.*' => ['integer'],
            'fields' => ['required', 'array', 'min:1'],
            'fields.*' => [Rule::in(['title', 'description', 'images', 'weight'])],
        ]);

        $publications = ListingPublication::query()->whereKey($data['publications'])->with('account')->get();
        $tenantId = (int) TenantContext::current()->id();
        $batches = [];

        DB::transaction(function () use ($publications, $data, $request, &$batches) {
            foreach ($publications->groupBy('channel_account_id') as $accountId => $group) {
                $account = $group->first()->account;

                if ($account === null || ! $account->isUsable()) {
                    continue;
                }

                $batch = ListingCopyBatch::query()->create([
                    'mode' => ListingCopyBatch::MODE_UPDATE,
                    'source_type' => ListingCopyBatch::SOURCE_PAKETPAS,
                    'target_account_id' => $accountId,
                    'options' => ['fields' => array_values(array_unique($data['fields']))],
                    'status' => ListingCopyBatch::STATUS_QUEUED,
                    'total' => $group->count(),
                    'created_by' => $request->user()?->id,
                ]);

                foreach ($group as $publication) {
                    $batch->items()->create([
                        'source_ref' => 'publication:'.$publication->id,
                        'source_label' => $publication->title,
                        'status' => ListingCopyItem::STATUS_PENDING,
                    ]);
                }

                $batches[] = $batch;
            }
        });

        if ($batches === []) {
            return back()->with('error', 'Toko produk terpilih tidak tersambung.');
        }

        foreach ($batches as $batch) {
            ProcessListingCopyBatch::dispatch($tenantId, (int) $batch->target_account_id, (int) $batch->id)->afterCommit();
        }

        return redirect()->route('admin.channels.studio.index', ['tab' => 'riwayat'])
            ->with('success', $publications->count().' produk toko diantrekan untuk diperbarui.');
    }

    // ------------------------------------------------------------ pembantu

    /** @return Collection<int, array<string, mixed>> */
    private function accounts(): Collection
    {
        return ChannelAccount::query()->orderBy('name')->get()->map(fn (ChannelAccount $a) => [
            'id' => $a->id,
            'name' => $a->name,
            'channel' => $a->channel,
            'channel_label' => match ($a->channel) {
                'shopee' => 'Shopee',
                'tiktok_shop' => 'TikTok Shop',
                default => ucfirst($a->channel),
            },
            'usable' => $a->isUsable(),
            'supported' => $this->catalog->supports($a),
            'listings' => $a->listings()->whereNull('removed_at')->distinct()->count('external_product_id'),
        ]);
    }

    private function sourceAccount(string $id): ChannelAccount
    {
        $account = ctype_digit($id) ? ChannelAccount::query()->find((int) $id) : null;

        if ($account === null || ! $this->catalog->supports($account)) {
            throw ValidationException::withMessages(['source' => 'Toko sumber tidak ditemukan atau belum didukung.']);
        }

        return $account;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, ChannelAccount>
     */
    private function targetAccounts(array $ids, ?ChannelAccount $source): Collection
    {
        $targets = ChannelAccount::query()->whereKey($ids)->get();

        if ($targets->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['targets' => 'Toko tujuan tidak ditemukan.']);
        }

        foreach ($targets as $target) {
            if (! $target->isUsable() || ! $this->catalog->supports($target)) {
                throw ValidationException::withMessages(['targets' => "Toko {$target->name} tidak tersambung atau belum didukung."]);
            }

            if ($source !== null && $target->id === $source->id) {
                throw ValidationException::withMessages(['targets' => 'Toko tujuan tidak boleh sama dengan toko sumber.']);
            }
        }

        return $targets;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function options(array $input): array
    {
        $validated = validator($input, [
            'price_adjust' => ['nullable', 'numeric', 'min:-90', 'max:500'],
            'price_round' => ['nullable', 'integer', Rule::in([0, 100, 500, 1000])],
            'stock_mode' => ['nullable', Rule::in(['paketpas', 'source', 'zero'])],
            'listed' => ['nullable', 'boolean'],
            'save_master' => ['nullable', 'boolean'],
        ])->validate();

        return [
            'price_adjust' => (float) ($validated['price_adjust'] ?? 0),
            'price_round' => (int) ($validated['price_round'] ?? 0),
            'stock_mode' => $validated['stock_mode'] ?? 'paketpas',
            'listed' => (bool) ($validated['listed'] ?? true),
            'save_master' => (bool) ($validated['save_master'] ?? true),
        ];
    }

    /**
     * @param  mixed  $input
     * @return array<string, mixed>
     */
    private function cleanOverrides($input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $validated = validator($input, self::OVERRIDE_RULES)->validate();

        return array_filter($validated, fn ($v) => $v !== null && $v !== '');
    }

    /**
     * @param  array<string, mixed>  $composed
     * @return array<string, mixed>
     */
    private function previewRow(string $ref, ProductDraft $draft, ChannelAccount $target, array $composed): array
    {
        $prices = collect($composed['skus'])->pluck('price')->filter(fn ($p) => $p !== null);

        return [
            'ref' => $ref,
            'target_account_id' => $target->id,
            'title' => $composed['title'],
            'description' => Str::limit($composed['description_plain'], 2000, ''),
            'image_url' => $this->imageUrl($draft->images[0] ?? null),
            'image_count' => count($composed['images']),
            'category_key' => DraftComposer::sourceKey($draft),
            'category_label' => $draft->categoryLabel,
            'category_name' => $composed['category_name'],
            'variant_count' => count($composed['skus']),
            'tiers' => array_map(fn ($t) => $t['name'], $draft->tiers),
            'skus' => array_slice(array_map(fn ($s) => [
                'label' => $s['label'], 'sku' => $s['sku'], 'price' => $s['price'], 'stock' => $s['stock'],
            ], $composed['skus']), 0, 50),
            'price_min' => $prices->min(),
            'price_max' => $prices->max(),
            'stock_total' => collect($composed['skus'])->sum('stock'),
            'weight_grams' => $composed['weight_grams'] ?: null,
            'dimensions' => $composed['dimensions'],
            'issues' => $composed['issues'],
            'ok' => $composed['ok'],
        ];
    }

    private function imageUrl(?string $ref): ?string
    {
        if ($ref === null) {
            return null;
        }

        return str_starts_with($ref, 'local:') ? Storage::disk('public')->url(substr($ref, 6)) : $ref;
    }
}
