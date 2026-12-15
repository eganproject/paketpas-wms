<?php

namespace App\Channels;

use App\Channels\Contracts\ChannelDriver;
use App\Channels\Drivers\FakeChannelDriver;
use App\Channels\Exceptions\UnknownChannel;
use Closure;

/**
 * Daftar driver marketplace yang tersedia. Driver dibuat sekali per proses.
 */
class ChannelRegistry
{
    /** @var array<string, class-string<ChannelDriver>|Closure(): ChannelDriver|ChannelDriver> */
    private array $drivers;

    /** @var array<string, ChannelDriver> */
    private array $resolved = [];

    public function __construct()
    {
        $this->drivers = (array) config('channels.drivers', []);
    }

    public static function current(): self
    {
        return app(self::class);
    }

    public function has(string $channel): bool
    {
        return isset($this->drivers[$channel]);
    }

    /** @return list<string> */
    public function channels(): array
    {
        return array_keys($this->drivers);
    }

    public function for(string $channel): ChannelDriver
    {
        if (isset($this->resolved[$channel])) {
            return $this->resolved[$channel];
        }

        $driver = $this->drivers[$channel] ?? throw new UnknownChannel("Channel {$channel} belum didukung.");

        $driver = match (true) {
            $driver instanceof ChannelDriver => $driver,
            $driver instanceof Closure => $driver(),
            default => app($driver),
        };

        if (! $driver instanceof ChannelDriver || $driver->channel() !== $channel) {
            throw new UnknownChannel("Driver untuk {$channel} tidak sah.");
        }

        return $this->resolved[$channel] = $driver;
    }

    /** @param  class-string<ChannelDriver>|Closure(): ChannelDriver|ChannelDriver  $driver */
    public function extend(string $channel, string|Closure|ChannelDriver $driver): void
    {
        $this->drivers[$channel] = $driver;
        unset($this->resolved[$channel]);
    }

    /** Pasang driver palsu (hanya untuk tes). */
    public static function fake(): FakeChannelDriver
    {
        $fake = new FakeChannelDriver;
        static::current()->extend($fake->channel(), $fake);

        return $fake;
    }
}
