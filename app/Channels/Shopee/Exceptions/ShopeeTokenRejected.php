<?php

namespace App\Channels\Shopee\Exceptions;

use App\Channels\Exceptions\ChannelAuthExpired;

/** Access token ditolak (kedaluwarsa atau sudah diganti). Driver memperbarui token sekali lalu mengulang. */
class ShopeeTokenRejected extends ChannelAuthExpired implements ShopeeError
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
