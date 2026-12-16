<?php

namespace App\Http\Controllers\Admin\Platform;

use App\Billing\ModuleAccess;
use App\Billing\UsageMeter;
use App\Http\Controllers\Controller;
use App\Http\Middleware\NextFrontendResponses;
use App\Models\ChannelAccount;
use App\Models\Invoice;
use App\Models\Outbound;
use App\Models\Plan;
use App\Models\PlatformAuditLog;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\PlatformAudit;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantProvisioner;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Halaman admin platform: daftar klien (tenant), detail satu klien (profil,
 * kontrak, langganan, modul, pemakaian, pengguna, riwayat), membuat klien
 * baru beserta admin pertamanya, menonaktifkan klien, dan token API stok.
 * Data operasional klien hanya dibuka sebagai angka ringkas (jumlah pesanan,
 * toko, pengguna), tidak pernah isi pesanan atau stoknya.
 */
class TenantController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:platform.tenants')];
    }

    public function index(TenantContext $context): View
    {
        $tenants = Tenant::query()
            ->withCount(['users' => fn ($query) => $query->withoutGlobalScope(TenantScope::class)])
            ->orderBy('id')
            ->get();

        $modules = app(ModuleAccess::class);
        // Status modul tiap klien: setelan manual dan hasil akhirnya.
        $moduleState = $tenants->mapWithKeys(fn (Tenant $tenant) => [$tenant->id => $this->moduleState($modules, $tenant->id)]);

        [$subscriptions, $lastLogins] = $context->withoutTenancy(fn () => [
            Subscription::query()->withoutGlobalScope(TenantScope::class)->with('plan')->get()->keyBy('tenant_id'),
            User::query()->withoutGlobalScope(TenantScope::class)
                ->whereNotNull('tenant_id')
                ->selectRaw('tenant_id, max(last_login_at) as last_login_at')
                ->groupBy('tenant_id')
                ->pluck('last_login_at', 'tenant_id'),
        ]);

        // Ringkas per klien untuk kolom daftar: paket, status, login terakhir.
        $summary = $tenants->mapWithKeys(function (Tenant $tenant) use ($subscriptions, $lastLogins) {
            /** @var Subscription|null $sub */
            $sub = $subscriptions->get($tenant->id);
            $last = $lastLogins->get($tenant->id);

            return [$tenant->id => [
                'plan' => $sub?->plan?->name,
                'status' => $sub?->status,
                'status_label' => $sub?->statusLabel(),
                'paid_through' => $sub?->paidThrough()?->toIso8601String(),
                'last_login_at' => $last ? \Illuminate\Support\Carbon::parse($last)->toIso8601String() : null,
            ]];
        });

        return view('admin.platform.tenants.index', compact('tenants', 'moduleState', 'summary'));
    }

    /**
     * Detail satu klien untuk pemilik Paketpas: profil & kontak, kontrak,
     * langganan dan tagihan, modul, pemakaian, pengguna, toko, dan riwayat.
     */
    public function show(Tenant $tenant, TenantContext $context, UsageMeter $meter): View
    {
        $tenant->loadCount(['users' => fn ($query) => $query->withoutGlobalScope(TenantScope::class)]);
        $modules = app(ModuleAccess::class);

        $data = $context->run($tenant->id, function () use ($tenant) {
            $subscription = Subscription::query()->with('plan')->first();
            $monthStart = now()->startOfMonth();
            $orders = [];

            // Enam bulan terakhir, satu kueri per bulan supaya sama di SQLite/PostgreSQL.
            for ($i = 5; $i >= 0; $i--) {
                $start = $monthStart->copy()->subMonthsNoOverflow($i);
                $orders[] = [
                    'month' => $start->format('Y-m'),
                    'label' => $start->translatedFormat('M Y'),
                    'count' => Outbound::query()
                        ->where('created_at', '>=', $start)
                        ->where('created_at', '<', $start->copy()->addMonthNoOverflow())
                        ->count(),
                ];
            }

            return [
                'subscription' => $subscription,
                'users' => User::query()
                    ->with('role:id,name')
                    ->orderByDesc('is_active')->orderBy('name')
                    ->get(['id', 'tenant_id', 'role_id', 'name', 'email', 'is_active', 'last_login_at', 'created_at']),
                'stores' => ChannelAccount::query()->orderBy('channel')->orderBy('name')
                    ->get(['id', 'tenant_id', 'channel', 'name', 'status', 'is_active', 'last_order_poll_at', 'last_webhook_at', 'created_at']),
                'invoices' => Invoice::query()
                    ->with(['payments' => fn ($q) => $q->latest('id')])
                    ->latest('issued_at')->latest('id')->limit(36)->get(),
                'events' => $subscription
                    ? SubscriptionEvent::query()->where('subscription_id', $subscription->id)->latest('id')->limit(50)->get()
                    : collect(),
                'orders' => $orders,
                'lastOrderAt' => Outbound::query()->max('created_at'),
            ];
        });

        $users = $data['users'];
        $lastLogin = $users->max('last_login_at');

        return view('admin.platform.tenants.show', [
            'tenant' => $tenant,
            'subscription' => $data['subscription'],
            'modules' => $this->moduleState($modules, $tenant->id),
            'usage' => $meter->report($tenant->id),
            'users' => $users,
            'stores' => $data['stores'],
            'invoices' => $data['invoices'],
            'events' => $data['events'],
            'audit' => PlatformAuditLog::query()->where('client_tenant_id', $tenant->id)->latest('id')->limit(100)->get(),
            'orders' => $data['orders'],
            'plans' => Plan::query()->orderBy('sort_order')->orderBy('id')->get(),
            'activity' => [
                'last_login_at' => $lastLogin?->toIso8601String(),
                'last_order_at' => $data['lastOrderAt'] ? \Illuminate\Support\Carbon::parse($data['lastOrderAt'])->toIso8601String() : null,
                'active_users' => $users->where('is_active', true)->count(),
                // Pengguna aktif yang login dalam 7 hari terakhir.
                'users_seen_7d' => $users->filter(fn (User $u) => $u->is_active && $u->last_login_at?->gte(now()->subDays(7)))->count(),
            ],
            'billing' => [
                'open_total' => (int) $data['invoices']->where('status', Invoice::OPEN)->sum('total'),
                'paid_total' => (int) $data['invoices']->where('status', Invoice::PAID)->sum('total'),
                'setup_fee_default' => (int) config('billing.setup_fee', 0),
                'setup_fee_description' => (string) config('billing.setup_fee_description', 'Implementasi & Kustomisasi'),
                'default_contract_months' => (int) config('billing.min_contract_months', 6),
            ],
        ]);
    }

    /** Profil, kontak, dan kontrak klien. */
    public function updateProfile(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate([
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\-\s.]*$/'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'business_type' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'contract_started_on' => ['nullable', 'date_format:Y-m-d'],
            'contract_months' => ['nullable', 'integer', 'min:1', 'max:120'],
        ], [
            'contact_phone.regex' => 'Nomor telepon hanya boleh berisi angka, spasi, +, -, dan tanda kurung.',
        ]);

        $before = $this->profileSnapshot($tenant);
        $tenant->fill($data)->save();
        $changes = PlatformAudit::diff($before, $this->profileSnapshot($tenant->refresh()));

        if ($changes !== []) {
            PlatformAudit::record($tenant, 'tenant.profile', 'Profil/kontrak diubah: '.implode(', ', array_keys($changes)), $changes);
        }

        return back()->with('success', "Profil {$tenant->name} disimpan.");
    }

    public function store(Request $request, TenantProvisioner $provisioner): RedirectResponse
    {
        $request->merge([
            'slug' => Str::slug((string) ($request->input('slug') ?: $request->input('name'))),
            'admin_email' => Str::lower((string) $request->input('admin_email')),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', Rule::unique('tenants', 'slug')],
            'admin_name' => ['required', 'string', 'max:255'],
            // Email login unik di seluruh Paketpas (lihat catatan di PR #9).
            'admin_email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'admin_password' => ['required', 'string', 'min:8'],
        ]);

        ['tenant' => $tenant] = $provisioner->create(
            $data['name'], $data['slug'], $data['admin_name'], $data['admin_email'], $data['admin_password'],
        );

        PlatformAudit::record($tenant, 'tenant.created', "Klien dibuat, admin pertama {$data['admin_email']}");

        return back()->with('success', "Klien {$tenant->name} dibuat. Admin pertamanya bisa login dengan {$data['admin_email']}.");
    }

    public function update(Request $request, Tenant $tenant): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
            // Setelan manual modul berbayar: ikut paket / selalu aktif / selalu mati.
            'modules' => ['sometimes', 'array'],
            'modules.*' => ['string', Rule::in(array_keys(ModuleAccess::OVERRIDE_LABELS))],
        ]);
        $data['is_active'] = $request->boolean('is_active');

        if (! $data['is_active'] && $tenant->id === $request->user()->tenant_id) {
            throw ValidationException::withMessages([
                'is_active' => 'Tenant Anda sendiri tidak bisa dinonaktifkan dari sini.',
            ]);
        }

        $modules = app(ModuleAccess::class);
        $before = ['name' => $tenant->name, 'is_active' => $tenant->is_active, 'modules' => $tenant->moduleOverrides()];
        $openBefore = collect(ModuleAccess::codes())->mapWithKeys(fn ($code) => [$code => $modules->enabled($tenant->id, $code)]);

        foreach (array_intersect_key($data['modules'] ?? [], ModuleAccess::MODULES) as $module => $mode) {
            $tenant->setModuleOverride($module, $mode);
        }
        unset($data['modules']);

        $tenant->update($data);
        $modules->forget($tenant->id);
        $this->recordUpdate($tenant, $before, $openBefore->all(), $modules);

        // Akuntansi baru dibuka/ditutup: jurnal dokumen selama tertutup dibuat
        // di latar belakang (juga dijalankan terjadwal tiap 5 menit).
        if (($openBefore[ModuleAccess::ACCOUNTING] ?? false) !== $modules->enabled($tenant->id, ModuleAccess::ACCOUNTING)) {
            \Illuminate\Support\Facades\Artisan::queue('accounting:catch-up', ['--tenant' => $tenant->id]);
        }

        $message = $tenant->is_active
            ? "Klien {$tenant->name} aktif."
            : "Klien {$tenant->name} dinonaktifkan. Penggunanya tidak bisa login dan token API-nya ditolak.";

        if (($openBefore[ModuleAccess::MULTI_WAREHOUSE] ?? false) && ! $modules->enabled($tenant->id, ModuleAccess::MULTI_WAREHOUSE)) {
            $message .= $this->strandedStockWarning($tenant);
        }

        return back()->with('success', $message);
    }

    /**
     * Multi Gudang baru ditutup: semua dokumen baru memakai gudang default,
     * padahal stok di gudang lain tetap di sana (tidak dihapus). Pemilik
     * diberi tahu supaya klien memindahkan stoknya dulu atau modulnya
     * dibuka lagi; tanpa itu pesanan bisa tertahan "stok tidak cukup".
     */
    private function strandedStockWarning(Tenant $tenant): string
    {
        $units = app(\App\Tenancy\TenantContext::class)->run($tenant->id, fn () => (int) \App\Models\WarehouseStock::query()
            ->whereIn('warehouse_id', \App\Models\Warehouse::query()->where('is_default', false)->select('id'))
            ->sum(\Illuminate\Support\Facades\DB::raw('stock + damaged_stock')));

        return $units > 0
            ? " Perhatian: masih ada {$units} unit stok di gudang selain gudang utama. Selama Multi Gudang mati, pesanan dan dokumen baru hanya memakai gudang utama, jadi pindahkan stok itu dulu (nyalakan sementara, buat Pindah Stok) supaya pesanan tidak tertahan."
            : '';
    }

    public function rotateStockApiToken(Request $request, Tenant $tenant, TenantProvisioner $provisioner): RedirectResponse|JsonResponse
    {
        $token = $provisioner->rotateStockApiToken($tenant);
        PlatformAudit::record($tenant, 'tenant.stock_api_token', 'Token API stok baru dibuat (token lama tidak berlaku)');

        if (NextFrontendResponses::wantsNext($request)) {
            // Flash berisi token disaring dari JSON (nama kuncinya rahasia), jadi
            // tampilan Next.js menerima token sekali di jawaban ini saja, sama
            // seperti Blade yang menampilkannya sekali setelah redirect.
            return response()->json([
                'redirect' => '/admin/platform/tenants',
                'flash' => ['success' => "Token API stok baru untuk {$tenant->name} dibuat. Token lama tidak berlaku lagi."],
                'new_stock_api_key' => ['tenant' => $tenant->name, 'value' => $token],
            ])->header('Cache-Control', 'no-store, private');
        }

        return back()
            ->with('success', "Token API stok baru untuk {$tenant->name} dibuat. Token lama tidak berlaku lagi.")
            ->with('stock_api_token', ['tenant' => $tenant->name, 'token' => $token]);
    }

    /**
     * Status tiap modul untuk satu klien: setelan manual, hasil akhir, dan
     * modul yang dibutuhkan (bila katalog menyebutkannya).
     *
     * @return array<string, array{source: string, enabled: bool}>
     */
    private function moduleState(ModuleAccess $modules, int $tenantId): array
    {
        return collect(ModuleAccess::codes())
            ->mapWithKeys(fn (string $code) => [$code => [
                'source' => $modules->source($tenantId, $code),
                'enabled' => $modules->enabled($tenantId, $code),
            ]])->all();
    }

    /**
     * @param  array{name: string, is_active: bool, modules: array<string, bool>}  $before
     * @param  array<string, bool>  $openBefore
     */
    private function recordUpdate(Tenant $tenant, array $before, array $openBefore, ModuleAccess $modules): void
    {
        if ($before['name'] !== $tenant->name) {
            PlatformAudit::record($tenant, 'tenant.renamed', "Nama diubah dari {$before['name']}", ['name' => [$before['name'], $tenant->name]]);
        }

        if ($before['is_active'] !== $tenant->is_active) {
            PlatformAudit::record($tenant, $tenant->is_active ? 'tenant.activated' : 'tenant.deactivated',
                $tenant->is_active ? 'Klien diaktifkan' : 'Klien dinonaktifkan (tidak bisa login, API ditolak)',
                ['is_active' => [$before['is_active'], $tenant->is_active]]);
        }

        $labels = ModuleAccess::OVERRIDE_LABELS;
        $after = $tenant->moduleOverrides();

        foreach (ModuleAccess::codes() as $code) {
            $old = array_key_exists($code, $before['modules']) ? ($before['modules'][$code] ? ModuleAccess::OVERRIDE_ON : ModuleAccess::OVERRIDE_OFF) : ModuleAccess::OVERRIDE_PLAN;
            $new = array_key_exists($code, $after) ? ($after[$code] ? ModuleAccess::OVERRIDE_ON : ModuleAccess::OVERRIDE_OFF) : ModuleAccess::OVERRIDE_PLAN;
            $nowOpen = $modules->enabled($tenant->id, $code);

            if ($old === $new && ($openBefore[$code] ?? null) === $nowOpen) {
                continue;
            }

            PlatformAudit::record($tenant, 'module.'.$code, sprintf(
                'Modul %s: %s -> %s (sekarang %s)',
                ModuleAccess::label($code), $labels[$old] ?? $old, $labels[$new] ?? $new, $nowOpen ? 'terbuka' : 'tertutup',
            ), ['module' => [$code, $code], 'setting' => [$old, $new], 'enabled' => [$openBefore[$code] ?? null, $nowOpen]]);
        }
    }

    /** @return array<string, mixed> */
    private function profileSnapshot(Tenant $tenant): array
    {
        $snapshot = [];

        foreach (Tenant::PROFILE_FIELDS as $field) {
            $value = $tenant->getAttribute($field);
            $snapshot[$field] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }

        return $snapshot;
    }
}
