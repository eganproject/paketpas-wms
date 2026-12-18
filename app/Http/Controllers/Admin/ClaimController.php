<?php

namespace App\Http\Controllers\Admin;

use App\Access\FieldAccess;
use App\Billing\ModuleAccess;
use App\Channels\SettlementReconciler;
use App\Claims\ClaimCandidates;
use App\Claims\ClaimWorkflow;
use App\Http\Controllers\Controller;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\JournalEntry;
use App\Models\MarketplaceClaim;
use App\Models\MarketplaceClaimAttachment;
use App\Models\Product;
use App\Services\TableExport;
use App\Support\DateRange;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Klaim Retur & Barang Hilang (modul marketplace_claims). Lihat docs/KLAIM.md.
 *
 * Nilai klaim dihitung dari harga jual, jadi angka rupiahnya ikut grup data
 * sensitif fields.selling_price: pengguna tanpa izin itu tetap bisa membuat
 * klaim dan mengunggah bukti, tetapi tidak melihat maupun mengubah nilainya.
 */
class ClaimController extends Controller implements HasMiddleware
{
    /** Bukti: foto/dokumen sampai 10 MB, video kemas/unboxing sampai 50 MB. */
    private const FILE_RULES = ['file', 'mimes:jpg,jpeg,png,webp,heic,pdf,mp4,mov,webm,m4v', 'max:51200'];

    public function __construct(
        private readonly ClaimCandidates $candidates,
        private readonly ClaimWorkflow $workflow,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:claims.view'),
            new Middleware('can:claims.create', only: ['prefill', 'store', 'update', 'storeAttachments', 'destroyAttachment', 'destroy']),
            new Middleware('can:claims.resolve', only: ['status']),
        ];
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(['claims', 'candidates'])],
            'status' => ['nullable', Rule::in([...array_keys(MarketplaceClaim::STATUSES), 'open', 'overdue'])],
            'type' => ['nullable', Rule::in(array_keys(MarketplaceClaim::TYPES))],
            'kind' => ['nullable', Rule::in(array_keys(ClaimCandidates::KINDS))],
            'account' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $tab = $filters['tab'] ?? 'claims';

        $data = [
            'tab' => $tab,
            'statusLabels' => MarketplaceClaim::STATUSES,
            'typeLabels' => MarketplaceClaim::TYPES,
            'partyLabels' => MarketplaceClaim::PARTIES,
            'kindLabels' => ClaimCandidates::KINDS,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel']),
            'candidateCounts' => $this->candidates->counts(),
            'summary' => $this->summary(),
            'settings' => [
                'return_overdue_days' => (int) module_setting('claims.return_overdue_days'),
                'transit_overdue_days' => (int) module_setting('claims.transit_overdue_days'),
            ],
            'canCreate' => (bool) $request->user()?->can('claims.create'),
            'canResolve' => (bool) $request->user()?->can('claims.resolve'),
        ];

        if ($tab === 'candidates') {
            $data['candidates'] = $this->candidates->list($filters['kind'] ?? null, isset($filters['account']) ? (int) $filters['account'] : null);
        } else {
            $data['claims'] = $this->filtered($request)
                ->with('account:id,name,channel')
                ->withCount('attachments')
                ->orderByRaw("CASE WHEN status IN ('draft', 'submitted', 'approved') THEN 0 ELSE 1 END")
                ->orderByRaw('CASE WHEN deadline_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('deadline_date')
                ->orderByDesc('id')
                ->paginate(Listing::perPage($request, 50))
                ->withQueryString();
        }

        return view('admin.claims.index', $data);
    }

    /** Isian awal formulir klaim dari satu kejadian di "Perlu Diklaim" (atau kosong). */
    public function prefill(Request $request): View
    {
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(array_keys(ClaimCandidates::KINDS))],
            'id' => ['nullable', 'required_with:kind', 'integer'],
            'order' => ['nullable', 'string', 'max:100'],
        ]);

        $prefill = isset($data['kind'])
            ? $this->candidates->prefill($data['kind'], (int) $data['id'])
            : $this->manualPrefill($data['order'] ?? null);

        return view('admin.claims.prefill', $prefill + [
            'products' => $this->catalog(),
            'typeLabels' => MarketplaceClaim::TYPES,
            'partyLabels' => MarketplaceClaim::PARTIES,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $claim = DB::transaction(function () use ($request, $data) {
            $claim = MarketplaceClaim::query()->create($data['attributes'] + [
                'code' => MarketplaceClaim::nextCode(),
                'status' => MarketplaceClaim::STATUS_DRAFT,
                'user_id' => $request->user()?->id,
            ]);
            $claim->items()->createMany($data['items']);
            $claim->events()->create(['to_status' => MarketplaceClaim::STATUS_DRAFT, 'note' => 'Klaim dibuat.', 'user_id' => $request->user()?->id]);

            foreach ((array) $request->file('files', []) as $file) {
                MarketplaceClaimAttachment::storeFor($claim, $file, null, $request->user()?->id);
            }

            return $claim;
        });

        return redirect()->route('admin.claims.show', $claim)
            ->with('success', "Klaim {$claim->code} dibuat. Lengkapi bukti lalu catat saat sudah diajukan.");
    }

    public function show(Request $request, MarketplaceClaim $claim): View
    {
        $claim->load([
            'account:id,name,channel', 'items.product:id,sku,name,unit', 'attachments.user:id,name', 'events.user:id,name',
            'returnReceipt:id,code,status,date', 'channelReturn:id,external_return_id,status,reason,link_status,tracking_number,external_created_at',
            'shipmentOrder:id,tracking_number,shipped_at', 'user:id,name',
        ]);

        return view('admin.claims.show', [
            'claim' => $claim,
            'order' => $this->orderFinance($request, $claim),
            'statusLabels' => MarketplaceClaim::STATUSES,
            'typeLabels' => MarketplaceClaim::TYPES,
            'partyLabels' => MarketplaceClaim::PARTIES,
            'accounts' => ChannelAccount::query()->orderBy('name')->get(['id', 'name', 'channel']),
            'products' => $request->user()?->can('claims.create') ? $this->catalog() : [],
            'journal' => ModuleAccess::active(ModuleAccess::ACCOUNTING) && $request->user()?->can('journals.view')
                ? JournalEntry::query()->where('source_type', $claim->getMorphClass())->where('source_id', $claim->id)->first(['id', 'code', 'date', 'total'])
                : null,
            'canCreate' => (bool) $request->user()?->can('claims.create'),
            'canResolve' => (bool) $request->user()?->can('claims.resolve'),
        ]);
    }

    public function update(Request $request, MarketplaceClaim $claim): RedirectResponse
    {
        abort_unless(in_array($claim->status, [MarketplaceClaim::STATUS_DRAFT, MarketplaceClaim::STATUS_SUBMITTED], true), 422, 'Klaim yang sudah diputuskan tidak bisa diubah. Buka lagi statusnya bila perlu.');

        $data = $this->validated($request, $claim);

        DB::transaction(function () use ($claim, $data) {
            $claim->fill($data['attributes'])->save();

            if ($data['items'] !== null) {
                $claim->items()->delete();
                $claim->items()->createMany($data['items']);
            }
        });

        return back()->with('success', "Klaim {$claim->code} disimpan.");
    }

    public function status(Request $request, MarketplaceClaim $claim): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(MarketplaceClaim::STATUSES))],
            'note' => ['nullable', 'string', 'max:500'],
            'external_claim_ref' => ['nullable', 'string', 'max:100'],
            'approved_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'received_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'received_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        if (! FieldAccess::allows($request->user(), 'selling_price')) {
            // Tanpa izin nilai: dana dicatat sebesar nilai yang diklaim/disetujui.
            unset($data['approved_amount']);
            if ($data['status'] === MarketplaceClaim::STATUS_PAID) {
                $data['received_amount'] = $claim->approved_amount ?? $claim->claimed_amount;
            }
        }

        $this->workflow->move($claim, $data['status'], $data, $request->user());

        return back()->with('success', "Klaim {$claim->code}: ".MarketplaceClaim::STATUSES[$data['status']].'.');
    }

    public function storeAttachments(Request $request, MarketplaceClaim $claim): RedirectResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => self::FILE_RULES,
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'files.*.max' => 'Ukuran bukti paling besar 50 MB per file.',
            'files.*.mimes' => 'Bukti harus foto (JPG/PNG/WEBP/HEIC), video (MP4/MOV/WEBM), atau PDF.',
        ]);

        foreach ($request->file('files') as $file) {
            MarketplaceClaimAttachment::storeFor($claim, $file, $request->input('note'), $request->user()?->id);
        }

        return back()->with('success', count($request->file('files')).' bukti diunggah ke klaim '.$claim->code.'.');
    }

    public function attachment(MarketplaceClaim $claim, MarketplaceClaimAttachment $attachment)
    {
        abort_unless($attachment->marketplace_claim_id === $claim->id, 404);
        $disk = Storage::disk(MarketplaceClaimAttachment::DISK);
        abort_unless($disk->exists($attachment->path), 404);

        return $disk->response($attachment->path, $attachment->original_name, [
            'Cache-Control' => 'private, max-age=3600',
        ], 'inline');
    }

    public function destroyAttachment(MarketplaceClaim $claim, MarketplaceClaimAttachment $attachment): RedirectResponse
    {
        abort_unless($attachment->marketplace_claim_id === $claim->id, 404);
        abort_unless($claim->isOpen(), 422, 'Bukti klaim yang sudah selesai tidak bisa dihapus.');

        $attachment->delete();

        return back()->with('success', 'Bukti dihapus.');
    }

    public function destroy(MarketplaceClaim $claim): RedirectResponse
    {
        abort_unless(in_array($claim->status, [MarketplaceClaim::STATUS_DRAFT, MarketplaceClaim::STATUS_CANCELLED], true), 422, 'Hanya klaim yang belum diajukan atau dibatalkan yang bisa dihapus.');

        DB::transaction(function () use ($claim) {
            // Hapus per baris supaya file bukti ikut terhapus.
            $claim->attachments->each->delete();
            $claim->delete();
        });

        return redirect()->route('admin.claims.index')->with('success', "Klaim {$claim->code} dihapus.");
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->filtered($request)->with('account:id,name')->orderBy('id')->limit(20000)->get();

        return TableExport::make('Klaim Retur & Barang Hilang')
            ->note('Dicetak '.now()->format('d/m/Y H:i'))
            ->sheet('Klaim', [
                ['No. Klaim', 'text'],
                ['Jenis', 'text'],
                ['Ditujukan ke', 'text'],
                ['Toko', 'text'],
                ['Pesanan', 'text'],
                ['Resi', 'text'],
                ['Kurir', 'text'],
                ['No. Tiket', 'text'],
                ['Tanggal Kejadian', 'date'],
                ['Batas Klaim', 'date'],
                ['Status', 'text'],
                ['Nilai Diklaim', 'sum', 'selling_price'],
                ['Nilai Disetujui', 'sum', 'selling_price'],
                ['Dana Diterima', 'sum', 'selling_price'],
                ['Tanggal Dana', 'date'],
                ['Catatan', 'text'],
            ], $rows->map(fn (MarketplaceClaim $c) => [
                $c->code,
                MarketplaceClaim::TYPES[$c->type] ?? $c->type,
                MarketplaceClaim::PARTIES[$c->party] ?? $c->party,
                $c->account?->name,
                $c->external_order_id,
                $c->tracking_number,
                $c->courier,
                $c->external_claim_ref,
                $c->incident_date,
                $c->deadline_date,
                MarketplaceClaim::STATUSES[$c->status] ?? $c->status,
                (float) $c->claimed_amount,
                $c->approved_amount === null ? null : (float) $c->approved_amount,
                $c->received_amount === null ? null : (float) $c->received_amount,
                $c->received_date,
                $c->resolution_note,
            ]))
            ->download('klaim-retur-hilang-'.now()->format('Ymd').'.xlsx');
    }

    private function filtered(Request $request): Builder
    {
        return MarketplaceClaim::query()
            ->when($request->input('status'), function (Builder $q, string $status) {
                match ($status) {
                    'open' => $q->whereIn('status', MarketplaceClaim::OPEN_STATUSES),
                    'overdue' => $q->where('status', MarketplaceClaim::STATUS_DRAFT)->where('deadline_date', '<', today()->toDateString()),
                    default => $q->where('status', $status),
                };
            })
            ->when($request->input('type'), fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($request->filled('account'), fn (Builder $q) => $q->where('channel_account_id', $request->integer('account')))
            ->when($request->filled('search'), function (Builder $q) use ($request) {
                $term = $request->string('search')->trim()->value();
                $q->where(fn (Builder $q) => $q->where('code', $term)
                    ->orWhere('external_order_id', $term)
                    ->orWhere('tracking_number', $term)
                    ->orWhere('external_claim_ref', $term));
            })
            ->tap(fn ($q) => DateRange::constrain($q, 'incident_date', $request->input('from'), $request->input('to')));
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $open = MarketplaceClaim::query()->whereIn('status', MarketplaceClaim::OPEN_STATUSES);

        return [
            'open' => (clone $open)->count(),
            'open_value' => (float) (clone $open)->sum(DB::raw('COALESCE(approved_amount, claimed_amount)')),
            'overdue' => MarketplaceClaim::query()->where('status', MarketplaceClaim::STATUS_DRAFT)
                ->where('deadline_date', '<', today()->toDateString())->count(),
            'due_soon' => MarketplaceClaim::query()->where('status', MarketplaceClaim::STATUS_DRAFT)
                ->whereBetween('deadline_date', [today()->toDateString(), today()->addDays(2)->toDateString()])->count(),
            'received_value' => (float) MarketplaceClaim::query()->where('status', MarketplaceClaim::STATUS_PAID)
                ->where('received_date', '>=', today()->subDays(30)->toDateString())->sum('received_amount'),
            'rejected' => MarketplaceClaim::query()->where('status', MarketplaceClaim::STATUS_REJECTED)
                ->where('resolved_at', '>=', now()->subDays(30))->count(),
            'counts' => MarketplaceClaim::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
        ];
    }

    /**
     * Dana pesanan dari Rekonsiliasi Dana (bila modulnya terbuka dan pengguna
     * berizin), supaya dana klaim yang masuk bisa dicocokkan dengan pencairan.
     *
     * @return array<string, mixed>|null
     */
    private function orderFinance(Request $request, MarketplaceClaim $claim): ?array
    {
        if (! $claim->channel_order_id) {
            return null;
        }

        $order = ChannelOrder::query()->find($claim->channel_order_id, [
            'id', 'external_order_id', 'status', 'total_amount', 'settlement_amount', 'payout_amount', 'payout_released_at',
            'courier', 'tracking_number', 'ordered_at', 'external_updated_at', 'recon_resolved_at',
        ]);

        if (! $order) {
            return null;
        }

        $user = $request->user();
        $recon = ModuleAccess::active(ModuleAccess::SETTLEMENTS) && $user?->can('settlements.view') && $user->can('fields.selling_price');
        $state = null;

        if ($recon) {
            [$sql, $bindings] = app(SettlementReconciler::class)->stateSql();
            $state = DB::table('channel_orders')->where('id', $order->id)->selectRaw("{$sql} as state", $bindings)->value('state');
        }

        return [
            'id' => $order->id,
            'external_order_id' => $order->external_order_id,
            'status' => $order->status,
            'ordered_at' => $order->ordered_at,
            'total_amount' => $order->total_amount,
            'recon' => $recon ? [
                'settlement_amount' => $order->settlement_amount,
                'payout_amount' => $order->payout_amount,
                'payout_released_at' => $order->payout_released_at,
                'state' => $state,
                'state_label' => SettlementReconciler::STATES[$state] ?? null,
            ] : null,
        ];
    }

    /** @return array{draft: array<string, mixed>, items: list<array<string, mixed>>} */
    private function manualPrefill(?string $orderNumber): array
    {
        $order = $orderNumber
            ? ChannelOrder::query()->with('items')->where(fn ($q) => $q->where('external_order_id', $orderNumber)->orWhere('tracking_number', $orderNumber))->first()
            : null;

        return [
            'draft' => [
                'type' => MarketplaceClaim::TYPE_LOST,
                'party' => 'marketplace',
                'channel_account_id' => $order?->channel_account_id,
                'channel_order_id' => $order?->id,
                'shipment_order_id' => $order?->shipment_order_id,
                'external_order_id' => $order?->external_order_id ?? $orderNumber,
                'tracking_number' => $order?->tracking_number,
                'courier' => $order?->courier,
                'incident_date' => today()->toDateString(),
                'deadline_date' => today()->addDays(max(1, (int) module_setting('claims.deadline_days')))->toDateString(),
                'description' => null,
                'claimed_amount' => $order?->total_amount !== null ? (float) $order->total_amount : 0,
            ],
            'items' => $order ? $order->items->map(fn ($i) => [
                'product_id' => $i->product_id,
                'description' => $i->name,
                'quantity' => (int) $i->quantity,
                'unit_value' => (float) ($i->unit_price ?? 0),
            ])->all() : [],
            'found' => $order !== null,
        ];
    }

    /**
     * @return array{attributes: array<string, mixed>, items: list<array<string, mixed>>|null}
     */
    private function validated(Request $request, ?MarketplaceClaim $claim = null): array
    {
        $canValue = FieldAccess::allows($request->user(), 'selling_price');

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(MarketplaceClaim::TYPES))],
            'party' => ['required', Rule::in(array_keys(MarketplaceClaim::PARTIES))],
            'channel_account_id' => ['nullable', 'integer', TenantRule::exists('channel_accounts')],
            'channel_order_id' => ['nullable', 'integer', TenantRule::exists('channel_orders')],
            'channel_return_id' => ['nullable', 'integer', TenantRule::exists('channel_returns')],
            'return_receipt_id' => ['nullable', 'integer', TenantRule::exists('return_receipts')],
            'shipment_order_id' => ['nullable', 'integer', TenantRule::exists('shipment_orders')],
            'external_order_id' => ['nullable', 'string', 'max:64'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'courier' => ['nullable', 'string', 'max:100'],
            'external_claim_ref' => ['nullable', 'string', 'max:100'],
            'incident_date' => ['nullable', 'date_format:Y-m-d'],
            'deadline_date' => ['nullable', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:2000'],
            'claimed_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'items' => ['nullable', 'array', 'max:100'],
            'items.*.product_id' => ['nullable', 'integer', TenantRule::exists('products')],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99999'],
            'items.*.unit_value' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => self::FILE_RULES,
        ], [
            'files.*.max' => 'Ukuran bukti paling besar 50 MB per file.',
            'files.*.mimes' => 'Bukti harus foto (JPG/PNG/WEBP/HEIC), video (MP4/MOV/WEBM), atau PDF.',
        ]);

        if (! filled($data['external_order_id'] ?? null) && ! filled($data['tracking_number'] ?? null)) {
            throw ValidationException::withMessages(['external_order_id' => 'Isi nomor pesanan atau nomor resi.']);
        }

        // Pesanan dari toko lain tidak boleh tertaut ke klaim toko ini.
        if (! empty($data['channel_order_id'])) {
            $data['channel_account_id'] = ChannelOrder::query()->whereKey($data['channel_order_id'])->value('channel_account_id');
        }

        $previous = $claim?->items()->get()->values();
        $items = array_key_exists('items', $data) && $data['items'] !== null
            ? collect($data['items'])->values()->map(function (array $item, int $i) use ($canValue, $previous) {
                $value = $canValue ? (float) ($item['unit_value'] ?? 0) : (float) ($previous[$i]->unit_value ?? 0);

                return [
                    'product_id' => $item['product_id'] ?? null,
                    'description' => $item['description'] ?? null,
                    'quantity' => (int) $item['quantity'],
                    'unit_value' => round($value, 2),
                ];
            })->filter(fn ($i) => $i['product_id'] || filled($i['description']))->values()->all()
            : null;

        $attributes = collect($data)->only([
            'type', 'party', 'channel_account_id', 'channel_order_id', 'channel_return_id', 'return_receipt_id',
            'shipment_order_id', 'external_order_id', 'tracking_number', 'courier', 'external_claim_ref',
            'incident_date', 'deadline_date', 'description',
        ])->all();

        if ($canValue) {
            $attributes['claimed_amount'] = isset($data['claimed_amount']) && $data['claimed_amount'] !== ''
                ? round((float) $data['claimed_amount'], 2)
                : round(collect($items ?? [])->sum(fn ($i) => $i['unit_value'] * $i['quantity']), 2);
        } elseif ($claim === null) {
            // Pembuat tanpa izin nilai: nilai dihitung dari harga jual pesanan.
            $attributes['claimed_amount'] = $this->valueFromOrder($attributes['channel_order_id'] ?? null, $items ?? []);
        }

        if ($claim === null && $items === null) {
            $items = [];
        }

        return ['attributes' => $attributes, 'items' => $items];
    }

    /** @param  list<array<string, mixed>>  $items */
    private function valueFromOrder(?int $orderId, array $items): float
    {
        $sum = round(collect($items)->sum(fn ($i) => $i['unit_value'] * $i['quantity']), 2);

        return $sum > 0 ? $sum : (float) ($orderId ? ChannelOrder::query()->whereKey($orderId)->value('total_amount') : 0);
    }

    /** @return Collection<int, Product> */
    private function catalog()
    {
        return Product::query()->orderBy('sku')->get(['id', 'sku', 'name', 'unit', 'barcode']);
    }
}
