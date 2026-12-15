<?php

namespace App\Channels\Data;

use Carbon\CarbonInterface;

/**
 * Token toko hasil otorisasi/perpanjangan. Tidak pernah diserialisasi ke
 * antrean atau log: __debugInfo dan __serialize sengaja menyembunyikannya.
 */
final class CredentialSet
{
    /**
     * @param  array<string, string>  $secrets
     */
    public function __construct(
        #[\SensitiveParameter] private readonly array $secrets,
        public readonly ?CarbonInterface $accessTokenExpiresAt = null,
        public readonly ?CarbonInterface $refreshTokenExpiresAt = null,
    ) {
    }

    /** @return array<string, string> */
    public function secrets(): array
    {
        return $this->secrets;
    }

    public function __debugInfo(): array
    {
        return ['secrets' => '[disembunyikan]', 'accessTokenExpiresAt' => $this->accessTokenExpiresAt];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Kredensial toko tidak boleh diserialisasi.');
    }
}
