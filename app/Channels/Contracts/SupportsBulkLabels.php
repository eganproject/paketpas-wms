<?php

namespace App\Channels\Contracts;

use App\Channels\Data\LabelBatch;
use App\Models\ChannelAccount;

/**
 * Driver yang bisa mengambil label resi banyak pesanan sekaligus, jauh
 * lebih cepat daripada memanggil shippingLabel() satu per satu (Shopee:
 * satu dokumen per 50 pesanan; TikTok Shop: panggilan paralel). Dipakai
 * ChannelShipping::labels() untuk cetak label massal.
 */
interface SupportsBulkLabels
{
    /**
     * @param  list<string>  $externalOrderIds
     */
    public function shippingLabels(ChannelAccount $account, array $externalOrderIds): LabelBatch;
}
