<?php

namespace App\Channels\Data;

use Carbon\CarbonInterface;

/** Dana yang dicairkan marketplace untuk satu pesanan. */
final class PayoutLine
{
    public function __construct(
        public readonly string $externalOrderId,
        public readonly string $amount,
        public readonly ?CarbonInterface $releasedAt,
        public readonly string $reference = '',
    ) {}
}
