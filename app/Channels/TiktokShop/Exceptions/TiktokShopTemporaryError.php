<?php

namespace App\Channels\TiktokShop\Exceptions;

use App\Channels\Exceptions\ChannelException;

/** Galat TikTok Shop yang boleh diulang nanti (server sibuk, putus koneksi). */
class TiktokShopTemporaryError extends ChannelException implements TiktokShopError
{
    public function __construct(string $message, private readonly ?int $tiktokCode = null)
    {
        parent::__construct($message);
    }

    public function tiktokCode(): ?int
    {
        return $this->tiktokCode;
    }
}
