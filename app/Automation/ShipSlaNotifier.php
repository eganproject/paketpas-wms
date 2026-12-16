<?php

namespace App\Automation;

use App\Mail\ShipSlaAlertMail;
use App\Models\ShipmentOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Pengingat batas kirim: resi terbuka yang batas kirimnya tinggal
 * ship_sla.warn_hours jam lagi (atau sudah lewat) dikirim sekali lewat email
 * ke kepala gudang (pengguna aktif dengan izin imports.sla_alerts) dan email
 * tambahan. Resi ditandai dengan batas kirim yang diingatkan
 * (sla_alerted_for); bila batasnya berubah, resi itu diingatkan lagi.
 */
class ShipSlaNotifier implements Automation
{
    /** Paling banyak resi per email; sisanya ikut di putaran berikutnya. */
    public const BATCH = 300;

    public function run(): array
    {
        $orders = self::due(self::warnHours())
            ->where(fn (Builder $q) => $q->whereNull('shipment_orders.sla_alerted_for')
                ->orWhereColumn('shipment_orders.sla_alerted_for', '!=', 'shipment_orders.ship_by'))
            ->with('warehouse:id,name')
            ->orderBy('shipment_orders.ship_by')
            ->limit(self::BATCH)
            ->get(['shipment_orders.id', 'shipment_orders.tracking_number', 'shipment_orders.order_number', 'shipment_orders.marketplace',
                'shipment_orders.store_name', 'shipment_orders.ship_by', 'shipment_orders.warehouse_id']);

        if ($orders->isEmpty()) {
            return ['alerted' => 0];
        }

        $recipients = $this->recipients();

        if ($recipients === []) {
            // Tetap tampil di Dashboard; email menyusul begitu ada penerima.
            return ['alerted' => 0, 'pending' => $orders->count(), 'reason' => 'Tidak ada penerima.'];
        }

        Mail::to($recipients)->send(new ShipSlaAlertMail(
            Tenant::query()->whereKey(TenantContext::current()->require())->value('name'),
            self::warnHours(),
            $this->rows($orders),
            rtrim(config('app.url'), '/').'/app/orders',
        ));

        foreach ($orders->pluck('id')->chunk(500) as $ids) {
            ShipmentOrder::query()->whereKey($ids->all())->update(['sla_alerted_for' => DB::raw('ship_by')]);
        }

        return ['alerted' => $orders->count(), 'recipients' => count($recipients)];
    }

    public static function warnHours(): int
    {
        return max(1, (int) module_setting('ship_sla.warn_hours'));
    }

    /** Resi terbuka yang batas kirimnya sudah dekat atau lewat. */
    public static function due(int $hours): Builder
    {
        return ShipmentOrder::query()->open()
            ->whereNotNull('shipment_orders.ship_by')
            ->where('shipment_orders.ship_by', '<=', now()->addHours($hours));
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $users = User::query()->where('is_active', true)->with(['role.permissions', 'permissionOverrides'])->get()
            ->filter(fn (User $user) => $user->hasPermission('imports.sla_alerts'))
            ->pluck('email');

        return $users->concat(EmailList::parse((string) module_setting('ship_sla.extra_recipients')))
            ->filter()->map(fn ($email) => strtolower($email))->unique()->values()->all();
    }

    /** @param  Collection<int, ShipmentOrder>  $orders */
    private function rows(Collection $orders): array
    {
        $now = now();

        return $orders->map(fn (ShipmentOrder $order) => [
            'tracking' => $order->tracking_number,
            'order' => $order->order_number,
            'store' => trim(($order->marketplace ?? '').' '.($order->store_name ?? '')),
            'warehouse' => $order->warehouse?->name,
            'ship_by' => $order->ship_by->timezone('Asia/Jakarta')->translatedFormat('d M H:i'),
            'overdue' => $order->ship_by->lt($now),
        ])->groupBy(fn (array $row) => $row['warehouse'] ?? '-')->map->values()->all();
    }
}
