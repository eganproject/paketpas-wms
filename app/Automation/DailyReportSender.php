<?php

namespace App\Automation;

use App\Billing\ModuleAccess;
use App\Mail\DailyReportMail;
use App\Models\Material;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OwnerReportService;
use App\Support\DateRange;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * Laporan harian ke pemilik: angka kemarin (omzet, pesanan, kiriman) dan
 * posisi saat ini (pesanan terbuka/lewat batas, stok kritis, karantina).
 */
class DailyReportSender implements Automation
{
    public function __construct(
        private readonly OwnerReportService $reports,
        private readonly ModuleAccess $modules,
    ) {}

    public function run(): array
    {
        $recipients = $this->recipients();

        if ($recipients === []) {
            return ['sent' => false, 'reason' => 'Tidak ada penerima.'];
        }

        $data = $this->build(today()->subDay());
        Mail::to($recipients)->send(new DailyReportMail($data));

        return ['sent' => true, 'recipients' => count($recipients), 'day' => $data['day']];
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $emails = EmailList::parse((string) module_setting('daily_report.recipients'));

        if ($emails !== []) {
            return $emails;
        }

        return User::query()->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->where('is_super_admin', true))
            ->pluck('email')->filter()->map(fn ($email) => strtolower($email))->unique()->values()->all();
    }

    /** @return array<string, mixed> */
    public function build(Carbon $day): array
    {
        $tenantId = TenantContext::current()->require();
        $date = $day->toDateString();
        $sales = $this->reports->sales(new DateRange($date, $date), 'hari')['totals'];
        $threshold = (int) module_setting('daily_report.quarantine_threshold');

        $quarantine = (int) Product::singles()->sum('damaged_stock');

        return [
            'tenant' => Tenant::query()->whereKey($tenantId)->value('name'),
            'day' => $date,
            'day_label' => $day->translatedFormat('l, d F Y'),
            'sales' => [
                'orders' => $sales['orders'],
                'units' => $sales['units'],
                'revenue' => $sales['total_revenue'],
                'cancelled' => $sales['cancelled'],
                'manual_orders' => $sales['manual_orders'],
            ],
            'shipped' => Outbound::query()->where('type', Outbound::TYPE_MARKETPLACE)->where('status', Outbound::STATUS_POSTED)
                ->whereBetween('posted_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])->count(),
            'open_orders' => ShipmentOrder::query()->open()->count(),
            'overdue_orders' => ShipmentOrder::query()->deadline('overdue')->count(),
            'low_stock_count' => Product::lowStock()->where('is_active', true)->count(),
            'low_stock' => Product::lowStock()->where('is_active', true)->orderBy('stock')->orderBy('sku')->limit(10)
                ->get(['sku', 'name', 'stock', 'min_stock', 'unit'])->toArray(),
            'low_materials' => $this->modules->enabled($tenantId, ModuleAccess::MATERIALS)
                ? Material::query()->where('is_active', true)->where('min_stock', '>', 0)->whereColumn('stock', '<=', 'min_stock')->count()
                : null,
            'quarantine_units' => $quarantine,
            'quarantine_threshold' => $threshold,
            'quarantine_piling' => $quarantine >= $threshold,
            'quarantine_top' => Product::singles()->where('damaged_stock', '>', 0)->orderByDesc('damaged_stock')->limit(5)
                ->get(['sku', 'name', 'damaged_stock', 'unit'])->toArray(),
            'automation' => [
                'restock' => AutomationRunner::lastResult(Automations::RESTOCK),
                'planning' => AutomationRunner::lastResult(Automations::PLANNING),
            ],
            'app_url' => rtrim(config('app.url'), '/').'/app',
        ];
    }
}
