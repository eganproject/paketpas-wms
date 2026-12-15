<?php

namespace App\Billing\Gateways;

use App\Models\Payment;

final class PaymentAttempt
{
    public function __construct(
        public readonly Payment $payment,
        public readonly ?string $redirectUrl = null,
    ) {
    }
}
