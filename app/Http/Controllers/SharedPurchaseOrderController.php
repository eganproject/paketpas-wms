<?php

namespace App\Http\Controllers;

use App\Billing\ModuleAccess;
use App\Models\PurchaseOrder;
use App\Models\Tenant;
use App\Purchasing\PurchaseOrderShare;
use App\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * PDF PO untuk pemasok, dibuka dari tautan bertanda tangan (WhatsApp)
 * tanpa login. Tanda tangan mengunci tenant dan PO; tautan kedaluwarsa
 * setelah PurchaseOrderShare::LINK_DAYS hari.
 */
class SharedPurchaseOrderController extends Controller
{
    public function __invoke(int $tenant, int $purchaseOrder, TenantContext $context, ModuleAccess $modules): Response
    {
        abort_unless(Tenant::query()->whereKey($tenant)->where('is_active', true)->exists(), 404);
        abort_unless($modules->enabled($tenant, ModuleAccess::PURCHASING), 404);

        return $context->run($tenant, function () use ($purchaseOrder) {
            $order = PurchaseOrder::query()->findOrFail($purchaseOrder);
            abort_unless(PurchaseOrderShare::canShare($order), 404);

            return PurchaseOrderShare::pdf($order)->stream(PurchaseOrderShare::filename($order));
        });
    }
}
