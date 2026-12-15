<?php

namespace App\Channels\Shopee\Exceptions;

use App\Channels\Exceptions\ChannelException;

/** Galat Shopee yang boleh diulang nanti (server sibuk, putus koneksi). */
class ShopeeTemporaryError extends ChannelException implements ShopeeError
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
