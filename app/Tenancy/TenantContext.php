<?php

namespace App\Tenancy;

use Illuminate\Contracts\Auth\Factory as AuthFactory;

/**
 * Tenant (klien) yang sedang dilayani oleh request, perintah konsol, atau tes.
 *
 * Urutan penentuan:
 *  1. Tenant yang dipasang eksplisit lewat run() (API stok, mesin absen,
 *     perintah konsol --tenant).
 *  2. Tenant milik pengguna yang sudah login (web maupun aplikasi Android).
 *  3. Tenant cadangan (fallback) — hanya dipasang oleh tes dan konsol.
 *
 * Bila tidak ada satu pun, id() mengembalikan null dan semua query model
 * milik tenant otomatis kosong (fail-closed), serta penyimpanan data baru
 * ditolak. Lebih baik halaman kosong daripada data klien lain terlihat.
 */
class TenantContext
{
    /** @var list<int> */
    private array $stack = [];

    private ?int $fallback = null;

    private int $bypassDepth = 0;

    public function __construct(private readonly AuthFactory $auth)
    {
    }

    public static function current(): self
    {
        return app(self::class);
    }

    public function id(): ?int
    {
        if ($this->stack !== []) {
            return end($this->stack);
        }

        $userTenant = $this->authenticatedTenantId();

        return $userTenant ?? $this->fallback;
    }

    /**
     * Tenant saat ini; galat bila tidak ada. Dipakai saat menulis data dan
     * pada query mentah (DB::table) yang wajib dibatasi per tenant.
     */
    public function require(): int
    {
        return $this->id() ?? throw new MissingTenantException(
            'Tidak ada tenant aktif. Data milik klien tidak boleh dibaca atau ditulis tanpa tenant.'
        );
    }

    /**
     * Jalankan $callback sebagai tenant tertentu, lalu kembalikan keadaan semula.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(int $tenantId, callable $callback): mixed
    {
        $this->stack[] = $tenantId;

        try {
            return $callback();
        } finally {
            array_pop($this->stack);
        }
    }

    /**
     * Matikan pembatasan tenant sementara. Hanya untuk tugas tingkat platform
     * (mis. mencari mesin absen dari nomor serinya), bukan untuk halaman klien.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withoutTenancy(callable $callback): mixed
    {
        $this->bypassDepth++;

        try {
            return $callback();
        } finally {
            $this->bypassDepth--;
        }
    }

    public function isBypassed(): bool
    {
        return $this->bypassDepth > 0;
    }

    /** Hanya untuk tes dan perintah konsol. */
    public function setFallback(?int $tenantId): void
    {
        $this->fallback = $tenantId;
    }

    /**
     * Folder unggahan per tenant, mis. "tenants/3/products". Hanya untuk
     * berkas baru; berkas lama tetap di tempatnya karena path lengkapnya
     * tersimpan di basis data.
     */
    public function storageDir(string $dir): string
    {
        return 'tenants/'.$this->require().'/'.ltrim($dir, '/');
    }

    /** Kunci cache yang dipisah per tenant. */
    public function cacheKey(string $key): string
    {
        return 'tenant.'.$this->require().'.'.$key;
    }

    /**
     * Hanya membaca pengguna yang SUDAH dimuat oleh guard. Sengaja tidak
     * memicu pemuatan pengguna: pemuatan itu sendiri menjalankan query ke
     * tabel users, yang akan bertanya lagi ke sini (rekursi).
     */
    private function authenticatedTenantId(): ?int
    {
        if (! method_exists($this->auth, 'hasResolvedGuards') || ! $this->auth->hasResolvedGuards()) {
            return null;
        }

        $guard = $this->auth->guard();

        if (! $guard->hasUser()) {
            return null;
        }

        $tenantId = $guard->user()?->getAttribute('tenant_id');

        return $tenantId === null ? null : (int) $tenantId;
    }
}
