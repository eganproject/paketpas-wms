<?php

namespace App\Billing;

use App\Billing\Gateways\PaymentGateway;
use InvalidArgumentException;

class GatewayManager
{
    public function default(): PaymentGateway
    {
        return $this->gateway((string) config('billing.gateway', 'manual'));
    }

    public function gateway(string $key): PaymentGateway
    {
        $class = config("billing.gateways.{$key}");

        if (! is_string($class) || ! is_subclass_of($class, PaymentGateway::class)) {
            throw new InvalidArgumentException("Gateway pembayaran tidak dikenal: {$key}");
        }

        return app($class);
    }

    public function has(string $key): bool
    {
        $class = config("billing.gateways.{$key}");

        // Gateway palsu hanya ada di tes; di produksi dianggap tidak ada (404).
        if ($key === 'fake' && ! app()->environment('testing')) {
            return false;
        }

        return is_string($class) && is_subclass_of($class, PaymentGateway::class);
    }
}
