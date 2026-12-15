<?php

namespace App\Channels\Contracts;

use App\Channels\Data\OrderFinanceData;
use App\Models\ChannelAccount;

/** Driver yang bisa membaca rincian potongan dan dana diterima per pesanan. */
interface SupportsOrderFinance
{
    /** null = marketplace belum punya rincian untuk pesanan ini. */
    public function fetchOrderFinance(ChannelAccount $account, string $externalOrderId): ?OrderFinanceData;
}
