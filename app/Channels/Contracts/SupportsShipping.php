<?php

namespace App\Channels\Contracts;

use App\Models\ChannelAccount;

/**
 * Driver yang bisa mengatur kirim dan mengambil label resi dari
 * marketplace. Dipakai ChannelShipping, hanya bila CHANNEL_SHIPPING_ENABLED
 * menyala (endpoint ini belum diuji di sandbox). Lihat docs/FULFILLMENT.md.
 */
interface SupportsShipping
{
    /** Cara serah terima yang dikenali: antar sendiri ke titik kurir, atau dijemput. */
    public const METHODS = ['dropoff', 'pickup'];

    /**
     * Atur kirim satu pesanan. $method = cara yang diminta; bila toko tidak
     * menawarkannya, cara lain yang tersedia dipakai.
     *
     * @return string|null nomor resi bila marketplace langsung menerbitkannya
     */
    public function arrangeShipment(ChannelAccount $account, string $externalOrderId, string $method): ?string;

    /** Label resi (PDF). null = label belum siap, coba lagi nanti. */
    public function shippingLabel(ChannelAccount $account, string $externalOrderId): ?string;
}
