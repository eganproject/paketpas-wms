<?php

namespace App\Http\Controllers\Api;

use App\Channels\ChannelRegistry;
use App\Channels\Exceptions\ChannelPermanentError;
use App\Channels\Exceptions\InvalidWebhookSignature;
use App\Channels\WebhookIntake;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/webhooks/channels/{channel}
 *
 * Tanpa login: keaslian dibuktikan oleh tanda tangan marketplace. Toko yang
 * tidak dikenal tetap dijawab 200 (diabaikan), supaya marketplace tidak
 * terus mengulang dan supaya penebak tidak bisa memetakan toko mana yang
 * terdaftar di Paketpas.
 */
class ChannelWebhookController extends Controller
{
    public function __invoke(Request $request, string $channel, ChannelRegistry $registry, WebhookIntake $intake): JsonResponse
    {
        abort_unless($registry->has($channel), 404);

        try {
            $intake->receive($channel, $request->getContent(), $request->headers->all());
        } catch (InvalidWebhookSignature) {
            return response()->json(['ok' => false], 401);
        } catch (ChannelPermanentError) {
            return response()->json(['ok' => false], 422);
        }

        return response()->json(['ok' => true]);
    }
}
