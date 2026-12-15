<?php

namespace App\Channels\Shopee\Exceptions;

use App\Channels\Exceptions\ChannelPermanentError;

/** Permintaan ditolak Shopee dan tidak akan berhasil bila diulang apa adanya. */
class ShopeeRequestRejected extends ChannelPermanentError implements ShopeeError
{
    public function __construct(string $message, private readonly ?string $shopeeError = null)
    {
        parent::__construct($message);
    }

    public function shopeeError(): ?string
    {
        return $this->shopeeError;
    }
}
