<?php

namespace App\Channels\Exceptions;

/** Galat yang tidak akan sembuh bila diulang (data tidak sah, izin tidak ada). */
class ChannelPermanentError extends ChannelException
{
}
