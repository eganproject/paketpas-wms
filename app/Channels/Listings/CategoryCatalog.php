<?php

namespace App\Channels\Listings;

use App\Channels\ChannelRegistry;
use App\Channels\Contracts\SupportsListingPublish;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Models\ChannelAccount;
use Illuminate\Support\Facades\Cache;

/**
 * Kategori & atribut toko tujuan, disimpan di cache 24 jam per toko supaya
 * layar pemetaan dan antrean tidak memanggil marketplace berulang-ulang.
 */
class CategoryCatalog
{
    public const TTL_HOURS = 24;

    public function __construct(private readonly ChannelRegistry $registry) {}

    public function driver(ChannelAccount $account): SupportsListingPublish
    {
        $driver = $this->registry->has($account->channel) ? $this->registry->for($account->channel) : null;

        if (! $driver instanceof SupportsListingPublish) {
            throw new ChannelPermanentError('Marketplace toko ini belum mendukung salin produk.');
        }

        return $driver;
    }

    public function supports(ChannelAccount $account): bool
    {
        return $this->registry->has($account->channel) && $this->registry->for($account->channel) instanceof SupportsListingPublish;
    }

    /** @return array<string, array{id: string, parent_id: ?string, name: string, leaf: bool}> id => kategori */
    public function tree(ChannelAccount $account): array
    {
        return Cache::remember($this->key($account, 'categories'), now()->addHours(self::TTL_HOURS), function () use ($account) {
            $tree = [];

            foreach ($this->driver($account)->categories($account) as $row) {
                $tree[$row['id']] = $row;
            }

            return $tree;
        });
    }

    /** Nama lengkap kategori, mis. "Fashion › Kaos". */
    public function path(ChannelAccount $account, string $categoryId): ?string
    {
        $tree = $this->tree($account);

        if (! isset($tree[$categoryId])) {
            return null;
        }

        $names = [];
        $current = $tree[$categoryId];

        for ($depth = 0; $current !== null && $depth < 10; $depth++) {
            array_unshift($names, $current['name']);
            $current = $current['parent_id'] !== null ? ($tree[$current['parent_id']] ?? null) : null;
        }

        return implode(' › ', $names);
    }

    /**
     * Kategori daun yang namanya (atau nama induknya) memuat semua kata cari.
     *
     * @return list<array{id: string, name: string}>
     */
    public function search(ChannelAccount $account, string $query, int $limit = 40): array
    {
        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim($query))) ?: []));
        $out = [];

        foreach ($this->tree($account) as $id => $row) {
            if (! $row['leaf']) {
                continue;
            }

            $path = (string) $this->path($account, (string) $id);
            $haystack = mb_strtolower($path);

            foreach ($words as $word) {
                if (! str_contains($haystack, $word)) {
                    continue 2;
                }
            }

            $out[] = ['id' => (string) $id, 'name' => $path];

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public function isLeaf(ChannelAccount $account, string $categoryId): bool
    {
        return (bool) ($this->tree($account)[$categoryId]['leaf'] ?? false);
    }

    /** @return list<array<string, mixed>> */
    public function attributes(ChannelAccount $account, string $categoryId): array
    {
        return Cache::remember(
            $this->key($account, 'attributes:'.$categoryId),
            now()->addHours(self::TTL_HOURS),
            fn () => $this->driver($account)->categoryAttributes($account, $categoryId),
        );
    }

    public function forget(ChannelAccount $account): void
    {
        Cache::forget($this->key($account, 'categories'));
    }

    private function key(ChannelAccount $account, string $what): string
    {
        return 'listing-studio:'.$account->channel.':'.$account->id.':'.$what;
    }
}
