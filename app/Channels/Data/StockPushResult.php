<?php

namespace App\Channels\Data;

final class StockPushResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?string $error = null,
    ) {
    }

    public static function ok(): self
    {
        return new self(true);
    }

    public static function failed(string $error): self
    {
        return new self(false, $error);
    }
}
