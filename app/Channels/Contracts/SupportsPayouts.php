<?php

namespace App\Channels\Contracts;

use App\Channels\Data\PayoutPage;
use App\Models\ChannelAccount;
use Carbon\CarbonInterface;

/**
 * Driver yang bisa membaca dana yang sudah dicairkan per pesanan, dipakai
 * Rekonsiliasi Dana (docs/REKONSILIASI-DANA.md).
 */
interface SupportsPayouts
{
    /** Lebar jendela waktu terbesar per panggilan (hari). */
    public function payoutWindowDays(): int;

    public function fetchPayouts(ChannelAccount $account, CarbonInterface $from, CarbonInterface $to, ?string $cursor = null): PayoutPage;
}
