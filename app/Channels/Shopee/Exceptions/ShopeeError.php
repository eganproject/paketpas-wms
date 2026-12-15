<?php

namespace App\Channels\Shopee\Exceptions;

/** Kode galat Shopee (field "error"), mis. error_param, error_server. */
interface ShopeeError
{
    public function shopeeError(): ?string;
}
