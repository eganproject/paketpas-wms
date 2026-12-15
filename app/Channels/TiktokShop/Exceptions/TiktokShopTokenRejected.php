<?php

namespace App\Channels\TiktokShop\Exceptions;

use App\Channels\Exceptions\ChannelAuthExpired;

/** Access token ditolak (105001/105002). Driver memperbarui token sekali lalu mengulang. */
class TiktokShopTokenRejected extends ChannelAuthExpired implements TiktokShopError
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
