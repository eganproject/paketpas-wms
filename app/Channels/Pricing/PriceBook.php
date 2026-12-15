<?php

namespace App\Channels\Pricing;

use App\Jobs\Channels\PushChannelPrices;
use App\Models\ChannelAccount;
use App\Models\ChannelPriceChange;
use App\Models\ChannelPriceOverride;
use App\Models\ChannelPriceRule;
use App\Models\Product;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Semua perubahan harga lewat sini, supaya setiap perubahan tercatat di
 * channel_price_changes (siapa, kapan, dari-ke) dan toko yang kirim
 * harganya menyala langsung diantrekan.
 */
class PriceBook
{
    public const RULE_FIELDS = ['markup_percent', 'markup_amount', 'rounding_step', 'rounding_mode', 'min_margin_percent'];

    /**
     * @param  array<int, float|null>  $prices  product id => harga dasar (null = kosongkan)
     * @return int jumlah yang berubah
     */
    public function setBasePrices(array $prices, ?User $user): int
    {
        $changed = 0;

        DB::transaction(function () use ($prices, $user, &$changed) {
            $products = Product::query()->whereKey(array_keys($prices))->get(['id', 'base_price']);

            foreach ($products as $product) {
                $old = self::value($product->base_price);
                $new = self::value($prices[$product->id]);

                if ($old === $new) {
                    continue;
                }

                // Lewat query, bukan save(): harga jual bukan data stok, jadi
                // pengamat stok (API stok, kirim stok marketplace) tidak perlu bangun.
                Product::query()->whereKey($product->id)->update(['base_price' => $new]);
                $this->log($user, 'base_price', $old, $new, productId: $product->id);
                $changed++;
            }
        });

        if ($changed > 0) {
            $this->queuePush(ChannelAccount::query()->get());
        }

        return $changed;
    }

    /**
     * @param  array<int, float|null>  $prices  product id => harga tetap (null = hapus)
     * @return int jumlah yang berubah
     */
    public function setOverrides(ChannelAccount $account, array $prices, ?User $user): int
    {
        $changed = 0;

        DB::transaction(function () use ($account, $prices, $user, &$changed) {
            $existing = ChannelPriceOverride::query()
                ->where('channel_account_id', $account->id)
                ->whereIn('product_id', array_keys($prices))
                ->get()
                ->keyBy('product_id');
            $known = Product::query()->whereKey(array_keys($prices))->pluck('id')->all();

            foreach ($known as $productId) {
                $row = $existing[$productId] ?? null;
                $old = self::value($row?->price);
                $new = self::value($prices[$productId]);

                if ($old === $new) {
                    continue;
                }

                if ($new === null) {
                    $row->delete();
                } elseif ($row) {
                    $row->update(['price' => $new]);
                } else {
                    ChannelPriceOverride::create(['channel_account_id' => $account->id, 'product_id' => $productId, 'price' => $new]);
                }

                $this->log($user, 'override', $old, $new, productId: $productId, accountId: $account->id);
                $changed++;
            }
        });

        if ($changed > 0) {
            $this->queuePush(collect([$account]));
        }

        return $changed;
    }

    /** Simpan aturan satu tingkat. */
    public function saveRule(string $scopeKey, array $data, ?User $user): ChannelPriceRule
    {
        return DB::transaction(function () use ($scopeKey, $data, $user) {
            $attributes = ChannelPriceRule::attributesFor($scopeKey);
            $rule = ChannelPriceRule::query()->firstOrNew(['scope_key' => $attributes['scope_key']]);
            $rule->fill($attributes);
            $before = $rule->exists ? $this->ruleValues($rule) : array_fill_keys(self::RULE_FIELDS, null);

            $rule->fill(array_intersect_key($data, array_flip(self::RULE_FIELDS)))->save();
            $after = $this->ruleValues($rule->refresh());

            foreach (self::RULE_FIELDS as $field) {
                if ($before[$field] !== $after[$field]) {
                    $this->log($user, $field, $before[$field], $after[$field], accountId: $rule->channel_account_id, scopeKey: $rule->scope_key);
                }
            }

            $this->queuePush($this->accountsFor($rule->scope_key));

            return $rule;
        });
    }

    /** Hapus aturan satu tingkat; tingkat di atasnya kembali berlaku. */
    public function deleteRule(string $scopeKey, ?User $user): bool
    {
        $rule = ChannelPriceRule::query()->where('scope_key', $scopeKey)->first();

        if ($rule === null) {
            return false;
        }

        DB::transaction(function () use ($rule, $user) {
            foreach ($this->ruleValues($rule) as $field => $value) {
                if ($value !== null) {
                    $this->log($user, $field, $value, null, accountId: $rule->channel_account_id, scopeKey: $rule->scope_key);
                }
            }

            $rule->delete();
        });

        $this->queuePush($this->accountsFor($scopeKey));

        return true;
    }

    public function setPricePush(ChannelAccount $account, bool $enabled, ?User $user): void
    {
        if ($account->price_push_enabled === $enabled) {
            return;
        }

        $account->forceFill(['price_push_enabled' => $enabled])->save();
        $this->log($user, 'price_push_enabled', $enabled ? 'mati' : 'nyala', $enabled ? 'nyala' : 'mati', accountId: $account->id);

        if ($enabled) {
            $this->queuePush(collect([$account]));
        }
    }

    /**
     * Antrekan kirim harga untuk toko yang saklarnya menyala. Tanpa
     * CHANNEL_SYNC_ENABLED tidak ada yang diantrekan.
     *
     * @param  Collection<int, ChannelAccount>  $accounts
     */
    public function queuePush(Collection $accounts): void
    {
        if (! config('channels.sync_enabled')) {
            return;
        }

        $tenantId = TenantContext::current()->require();

        foreach ($accounts as $account) {
            if ($account->price_push_enabled && $account->isUsable()) {
                dispatch(new PushChannelPrices($tenantId, $account->id, 'price_change'))->delay(now()->addSeconds(30));
            }
        }
    }

    /** Nilai pembanding/riwayat: angka tanpa nol berlebih, null tetap null. */
    public static function value(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return (string) $value;
        }

        $formatted = number_format((float) $value, 2, '.', '');

        return str_ends_with($formatted, '.00') ? substr($formatted, 0, -3) : $formatted;
    }

    /** @return array<string, string|null> */
    private function ruleValues(ChannelPriceRule $rule): array
    {
        $values = [];

        foreach (self::RULE_FIELDS as $field) {
            $values[$field] = self::value($rule->getAttribute($field));
        }

        return $values;
    }

    /** @return Collection<int, ChannelAccount> */
    private function accountsFor(string $scopeKey): Collection
    {
        return match (true) {
            str_starts_with($scopeKey, 'account:') => ChannelAccount::query()->whereKey((int) substr($scopeKey, 8))->get(),
            str_starts_with($scopeKey, 'channel:') => ChannelAccount::query()->where('channel', substr($scopeKey, 8))->get(),
            default => ChannelAccount::query()->get(),
        };
    }

    private function log(?User $user, string $field, ?string $old, ?string $new, ?int $productId = null, ?int $accountId = null, ?string $scopeKey = null): void
    {
        ChannelPriceChange::create([
            'user_id' => $user?->id,
            'product_id' => $productId,
            'channel_account_id' => $accountId,
            'scope_key' => $scopeKey,
            'field' => $field,
            'old_value' => $old === null ? null : mb_substr($old, 0, 40),
            'new_value' => $new === null ? null : mb_substr($new, 0, 40),
        ]);
    }
}
