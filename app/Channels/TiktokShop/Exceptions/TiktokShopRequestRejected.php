<?php

namespace App\Channels\TiktokShop\Exceptions;

use App\Channels\Exceptions\ChannelPermanentError;

/** Permintaan ditolak TikTok Shop dan tidak akan berhasil bila diulang apa adanya. */
class TiktokShopRequestRejected extends ChannelPermanentError implements TiktokShopError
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
