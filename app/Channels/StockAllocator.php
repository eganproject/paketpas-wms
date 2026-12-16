<?php

namespace App\Channels;

use App\Jobs\Channels\PushChannelStock;
use App\Models\AppSetting;
use App\Models\ChannelAccount;
use App\Models\ChannelStockAllocation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/**
 * Membagi stok tersedia barang biasa ke toko-toko yang kirim stoknya aktif.
 *
 *   1. Toko dengan jatah (per SKU, atau bawaan toko) meminta
 *      persen × tersedia (dibulatkan ke bawah) atau jumlah tetap.
 *   2. Bila total permintaan melebihi tersedia, semua jatah dipotong
 *      sebanding (dibulatkan ke bawah). Jumlah jatah tidak pernah melebihi
 *      stok tersedia.
 *   3. Sisa (tersedia − total jatah) untuk toko tanpa jatah, menurut aturan
 *      tenant: "shared" semua toko tanpa jatah melihat seluruh sisa (sama
 *      seperti sebelum ada alokasi), "split" sisa dibagi rata sehingga total
 *      semua toko tidak pernah melebihi stok, "hold" sisa tidak ditawarkan.
 *
 * Paket tidak dialokasikan sendiri: jumlah paket dihitung dari jatah
 * komponennya di toko itu (ChannelStockCalculator).
 *
 * Tanpa satu pun jatah dan dengan sisa "shared" (bawaan), hasilnya sama
 * persis dengan masukan.
 */
class StockAllocator
{
    public const SETTING = 'channel_stock_remainder';

    public const REMAINDER_SHARED = 'shared';

    public const REMAINDER_SPLIT = 'split';

    public const REMAINDER_HOLD = 'hold';

    public const REMAINDERS = [self::REMAINDER_SHARED, self::REMAINDER_SPLIT, self::REMAINDER_HOLD];

    public static function remainderLabels(): array
    {
        return [
            self::REMAINDER_SHARED => 'Dipakai bersama (tiap toko tanpa jatah melihat seluruh sisa)',
            self::REMAINDER_SPLIT => 'Dibagi rata ke toko tanpa jatah (tidak pernah oversell)',
            self::REMAINDER_HOLD => 'Ditahan (toko tanpa jatah melihat 0)',
        ];
    }

    public function remainderRule(): string
    {
        $value = AppSetting::get(self::SETTING);

        return in_array($value, self::REMAINDERS, true) ? $value : self::REMAINDER_SHARED;
    }

    /**
     * @param  array<int, int>  $free  product_id => unit tersedia (barang biasa)
     * @return array<int, int> product_id => unit yang boleh ditawarkan toko ini
     */
    public function forAccount(ChannelAccount $account, array $free): array
    {
        if ($free === []) {
            return [];
        }

        // Jatah hanya dibagi di antara toko yang mengambil dari sumber stok
        // yang sama (total semua gudang, atau gudang yang sama).
        $source = $this->sourceOf($account);
        $participants = $this->participants($account)
            ->filter(fn (ChannelAccount $a) => $this->sourceOf($a) === $source)
            ->values();
        $defaults = $participants->filter(fn (ChannelAccount $a) => in_array($a->stock_allocation_mode, ChannelStockAllocation::MODES, true));
        $overrides = ChannelStockAllocation::query()
            ->whereIn('product_id', array_keys($free))
            ->whereIn('channel_account_id', $participants->modelKeys())
            ->get()
            ->groupBy('product_id');

        $rule = $this->remainderRule();

        // Tanpa jatah dan sisa dipakai bersama: perilaku lama, tidak diubah.
        if ($defaults->isEmpty() && $overrides->isEmpty() && $rule === self::REMAINDER_SHARED) {
            return $free;
        }
        $result = [];

        foreach ($free as $productId => $available) {
            $shares = $this->split(
                max(0, (int) $available),
                $participants,
                $overrides->get($productId, collect())->keyBy('channel_account_id'),
                $rule,
            );
            $result[$productId] = $shares[$account->id] ?? 0;
        }

        return $result;
    }

    /**
     * Pembagian satu SKU ke semua toko peserta. Dipakai juga untuk pratinjau.
     *
     * @param  Collection<int, ChannelAccount>  $participants
     * @param  Collection<int, ChannelStockAllocation>  $overrides  per channel_account_id
     * @return array<int, int> channel_account_id => unit
     */
    public function split(int $available, Collection $participants, Collection $overrides, ?string $rule = null): array
    {
        $rule ??= $this->remainderRule();
        $requested = [];
        $unallocated = [];

        foreach ($participants as $account) {
            $override = $overrides->get($account->id);
            [$mode, $value] = $override
                ? [$override->mode, (int) $override->value]
                : [$account->stock_allocation_mode, (int) $account->stock_allocation_value];

            match ($mode) {
                ChannelStockAllocation::MODE_PERCENT => $requested[$account->id] = intdiv($available * min(100, max(0, $value)), 100),
                ChannelStockAllocation::MODE_FIXED => $requested[$account->id] = max(0, $value),
                default => $unallocated[] = $account->id,
            };
        }

        $total = array_sum($requested);
        $shares = [];

        foreach ($requested as $id => $qty) {
            // Dipotong sebanding bila permintaan melebihi stok; tidak pernah lebih.
            $shares[$id] = $total > $available && $total > 0 ? intdiv($qty * $available, $total) : $qty;
        }

        $remainder = max(0, $available - array_sum($shares));
        $count = count($unallocated);

        foreach ($unallocated as $index => $id) {
            $shares[$id] = match ($rule) {
                self::REMAINDER_HOLD => 0,
                self::REMAINDER_SPLIT => intdiv($remainder, $count) + ($index < $remainder % $count ? 1 : 0),
                default => $remainder,
            };
        }

        return $shares;
    }

    /**
     * Toko yang ikut dibagi: toko yang bisa dipakai dan kirim stoknya aktif,
     * ditambah toko yang sedang dihitung (mis. untuk pratinjau).
     *
     * @return Collection<int, ChannelAccount>
     */
    public function participants(?ChannelAccount $including = null): Collection
    {
        $accounts = ChannelAccount::query()
            ->usable()
            ->where('stock_push_enabled', true)
            ->orderBy('id')
            ->get(['id', 'name', 'channel', 'stock_allocation_mode', 'stock_allocation_value', 'stock_warehouse_id']);

        if ($including !== null && ! $accounts->contains('id', $including->id)) {
            $accounts->push($including);
        }

        return $accounts->sortBy('id')->values();
    }

    /**
     * Gudang sumber stok toko, atau null = jumlah semua gudang. Selalu null
     * bila modul Multi Gudang tertutup.
     */
    public function sourceOf(ChannelAccount $account): ?int
    {
        $id = $account->stock_warehouse_id ? (int) $account->stock_warehouse_id : null;

        return $id !== null && \App\Models\Warehouse::moduleEnabled() ? $id : null;
    }

    /** Jatah berubah: semua toko dihitung ulang (yang tidak berubah tidak dikirim). */
    public function repushAll(): void
    {
        $tenantId = TenantContext::current()->id();

        if ($tenantId === null || ! config('channels.sync_enabled')) {
            return;
        }

        $delay = now()->addSeconds((int) config('channels.stock.debounce_seconds', 30));

        ChannelAccount::query()->usable()->where('stock_push_enabled', true)->pluck('id')
            ->each(fn ($id) => PushChannelStock::dispatch($tenantId, (int) $id, 'allocation')->delay($delay));
    }
}
