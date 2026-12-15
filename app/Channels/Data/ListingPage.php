<?php

namespace App\Channels\Data;

final class ListingPage
{
    /**
     * @param  list<ListingData>  $listings
     */
    public function __construct(
        public readonly array $listings,
        public readonly ?string $nextCursor = null,
    ) {
    }
}
