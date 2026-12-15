<?php

namespace App\Channels\TiktokShop\Exceptions;

/** Kode galat TikTok Shop (field "code" selain 0). */
interface TiktokShopError
{
    public function tiktokCode(): ?int;
}
