<?php

namespace App\Http\Controllers\Api;

use App\Billing\GatewayManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pemberitahuan dari gateway pembayaran kelak. Transfer manual tidak punya
 * webhook (404). Setiap gateway wajib memeriksa tanda tangan sendiri.
 */
class BillingWebhookController extends Controller
{
    public function __invoke(Request $request, string $gateway, GatewayManager $gateways): JsonResponse
    {
        abort_unless($gateways->has($gateway), 404);

        $payment = $gateways->gateway($gateway)->handleWebhook($request);

        return response()->json(['ok' => true, 'known' => $payment !== null]);
    }
}
