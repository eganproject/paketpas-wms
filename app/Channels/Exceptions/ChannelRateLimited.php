<?php

namespace App\Channels\Exceptions;

/** Marketplace membatasi laju permintaan. Jangan diulang segera. */
class ChannelRateLimited extends ChannelException
{
    public function __construct(string $message = 'Marketplace membatasi permintaan.', public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }
}
