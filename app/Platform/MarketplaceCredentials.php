<?php

namespace App\Platform;

use App\Models\PlatformSetting;
use App\Models\PlatformSettingChange;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Kunci app partner marketplace (satu app untuk semua klien), diisi admin
 * platform di Admin Platform › Kunci Marketplace.
 *
 * Urutan sumber per kunci: nilai di basis data (terenkripsi APP_KEY), lalu
 * config yang berasal dari .env. Mengosongkan nilai di halaman menghapus
 * barisnya, jadi .env (bila ada) kembali dipakai.
 *
 * Didaftarkan sebagai scoped (AppServiceProvider): nilai dimuat sekali per
 * permintaan, dan worker antrean membuat instans baru untuk tiap pekerjaan,
 * jadi kunci baru langsung dipakai tanpa restart worker.
 */
class MarketplaceCredentials
{
    /**
     * kunci => [label, rahasia?]. Kunci sama dengan nama config-nya.
     *
     * @var array<string, array{label: string, secret: bool, channel: string, required: bool}>
     */
    public const FIELDS = [
        'shopee.environment' => ['label' => 'Lingkungan', 'secret' => false, 'channel' => 'shopee', 'required' => false],
        'shopee.partner_id' => ['label' => 'Partner ID', 'secret' => false, 'channel' => 'shopee', 'required' => true],
        'shopee.partner_key' => ['label' => 'Partner Key', 'secret' => true, 'channel' => 'shopee', 'required' => true],
        'shopee.push_key' => ['label' => 'Push Partner Key', 'secret' => true, 'channel' => 'shopee', 'required' => false],
        'tiktok_shop.app_key' => ['label' => 'App Key', 'secret' => false, 'channel' => 'tiktok_shop', 'required' => true],
        'tiktok_shop.app_secret' => ['label' => 'App Secret', 'secret' => true, 'channel' => 'tiktok_shop', 'required' => true],
        'tiktok_shop.service_id' => ['label' => 'Service ID', 'secret' => false, 'channel' => 'tiktok_shop', 'required' => false],
    ];

    public const SOURCE_DATABASE = 'database';

    public const SOURCE_ENV = 'env';

    /** @var array<string, string>|null */
    private ?array $stored = null;

    public function get(string $key): mixed
    {
        self::assertKnown($key);

        $stored = $this->stored()[$key] ?? null;

        return filled($stored) ? $stored : config($key);
    }

    public function string(string $key): string
    {
        return trim((string) $this->get($key));
    }

    /** database | env | null (belum diisi di mana pun). */
    public function source(string $key): ?string
    {
        self::assertKnown($key);

        return match (true) {
            filled($this->stored()[$key] ?? null) => self::SOURCE_DATABASE,
            filled(config($key)) => self::SOURCE_ENV,
            default => null,
        };
    }

    /**
     * Label kunci wajib yang belum diisi untuk satu marketplace.
     *
     * @return list<string>
     */
    public function missing(string $channel): array
    {
        $missing = [];

        foreach (self::FIELDS as $key => $field) {
            if ($field['channel'] === $channel && $field['required'] && blank($this->get($key))) {
                $missing[] = $field['label'];
            }
        }

        return $missing;
    }

    public function isComplete(string $channel): bool
    {
        return $this->missing($channel) === [];
    }

    /**
     * Simpan (atau kosongkan bila null/kosong) satu kunci dan catat jejaknya.
     * Mengembalikan true bila ada yang berubah.
     */
    public function put(string $key, ?string $value, ?User $by = null, ?string $ip = null): bool
    {
        self::assertKnown($key);
        $value = $value === null ? null : trim($value);
        $current = $this->stored()[$key] ?? null;

        if (blank($value) && $current === null) {
            return false;
        }

        if (filled($value) && $current === $value) {
            return false;
        }

        DB::transaction(function () use ($key, $value, $by, $ip) {
            if (blank($value)) {
                PlatformSetting::query()->whereKey($key)->delete();
            } else {
                PlatformSetting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $by?->id]);
            }

            PlatformSettingChange::query()->create([
                'key' => $key,
                'action' => blank($value) ? PlatformSettingChange::ACTION_CLEARED : PlatformSettingChange::ACTION_SET,
                'user_id' => $by?->id,
                'ip_address' => $ip,
            ]);
        });

        // Nilai tidak pernah ditulis ke log, hanya nama kuncinya.
        Log::info('Kunci marketplace diubah.', ['key' => $key, 'action' => blank($value) ? 'cleared' : 'set', 'user_id' => $by?->id]);

        $this->flush();

        return true;
    }

    /**
     * Semua nilai rahasia yang sedang berlaku, untuk disensor dari pesan galat.
     *
     * @return list<string>
     */
    public function secretValues(): array
    {
        $values = [];

        foreach (self::FIELDS as $key => $field) {
            if ($field['secret'] && strlen($value = $this->string($key)) >= 6) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /** Buang muatan; dibaca ulang dari basis data pada pemakaian berikutnya. */
    public function flush(): void
    {
        $this->stored = null;
    }

    /** @return array<string, string> */
    private function stored(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }

        $stored = [];

        try {
            $rows = DB::table('platform_settings')->whereIn('key', array_keys(self::FIELDS))->get(['key', 'value']);
        } catch (QueryException) {
            // Tabel belum ada (sebelum migrate): pakai .env saja.
            return $this->stored = [];
        }

        foreach ($rows as $row) {
            try {
                $stored[$row->key] = (string) decrypt($row->value, false);
            } catch (DecryptException) {
                // APP_KEY berganti: nilai lama tidak terbaca, perlu diisi ulang.
                Log::warning('Kunci marketplace tidak bisa dibuka (APP_KEY berganti?). Isi ulang di Kunci Marketplace.', ['key' => $row->key]);
            }
        }

        return $this->stored = $stored;
    }

    private static function assertKnown(string $key): void
    {
        if (! array_key_exists($key, self::FIELDS)) {
            throw new \InvalidArgumentException("Kunci marketplace tidak dikenal: {$key}");
        }
    }
}
