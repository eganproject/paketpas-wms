<?php

namespace App\Channels\Data;

final class PayoutPage
{
    /** @param  list<PayoutLine>  $lines */
    public function __construct(
        public readonly array $lines,
        public readonly ?string $nextCursor = null,
    ) {}
}
