<?php

namespace App\Billing;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Membuat invoice langganan: nomor urut, nominal rupiah utuh, pajak sesuai
 * config billing.tax, dan salinan data penerbit/pelanggan saat itu.
 * Satu invoice berlaku per periode per langganan; yang dibatalkan tetap
 * disimpan supaya nomornya tidak hilang.
 */
class InvoiceIssuer
{
    public static function periodEnd(Carbon $start, string $cycle): Carbon
    {
        return $cycle === Subscription::CYCLE_YEARLY
            ? $start->copy()->addYearNoOverflow()
            : $start->copy()->addMonthNoOverflow();
    }

    /** Invoice periode yang dimulai di $periodStart, bila sudah ada. */
    public function existing(Subscription $subscription, Carbon $periodStart): ?Invoice
    {
        return TenantContext::current()->run((int) $subscription->tenant_id, fn () => Invoice::query()
            ->where('subscription_id', $subscription->id)
            ->where('kind', Invoice::KIND_SUBSCRIPTION)
            ->where('period_start', $periodStart)
            ->where('status', '!=', Invoice::VOID)
            ->first());
    }

    public function issue(Subscription $subscription, Carbon $periodStart, Carbon $dueAt): Invoice
    {
        return TenantContext::current()->run((int) $subscription->tenant_id, function () use ($subscription, $periodStart, $dueAt) {
            if ($existing = $this->existing($subscription, $periodStart)) {
                return $existing;
            }

            $plan = $subscription->plan()->firstOrFail();
            $cycle = $subscription->billing_cycle;
            $periodEnd = self::periodEnd($periodStart, $cycle);
            $subtotal = $plan->price($cycle);
            [$taxLabel, $taxRate, $taxAmount] = $this->tax($subtotal);
            $tenant = $subscription->tenant()->first();

            return DB::transaction(function () use ($subscription, $plan, $cycle, $periodStart, $periodEnd, $dueAt, $subtotal, $taxLabel, $taxRate, $taxAmount, $tenant) {
                $now = now();
                $invoice = new Invoice([
                    'subscription_id' => $subscription->id,
                    'kind' => Invoice::KIND_SUBSCRIPTION,
                    'plan_id' => $plan->id,
                    'number' => $this->nextNumber($now),
                    'status' => Invoice::OPEN,
                    'billing_cycle' => $cycle,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'issued_at' => $now,
                    'due_at' => $dueAt,
                    'currency' => (string) config('billing.currency', 'IDR'),
                    'subtotal' => $subtotal,
                    'tax_label' => $taxLabel,
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'total' => $subtotal + $taxAmount,
                    'seller' => array_map(fn ($v) => $v === null ? null : (string) $v, (array) config('billing.seller', [])),
                    'buyer' => ['name' => $tenant?->name, 'code' => $tenant?->slug],
                ]);
                $invoice->save();

                $invoice->items()->create([
                    'description' => sprintf(
                        'Langganan Paketpas paket %s (%s), %s s/d %s',
                        $plan->name,
                        strtolower(Subscription::CYCLES[$cycle] ?? $cycle),
                        $periodStart->translatedFormat('j M Y'),
                        $periodEnd->translatedFormat('j M Y'),
                    ),
                    'quantity' => 1,
                    'unit_amount' => $subtotal,
                    'amount' => $subtotal,
                ]);

                return $invoice;
            });
        });
    }

    /**
     * Invoice sekali bayar (mis. Implementasi & Kustomisasi). Tidak terikat
     * periode: period_start/period_end diisi tanggal terbit supaya kolom
     * wajib terisi, dan tidak pernah dianggap tagihan periode langganan.
     */
    public function issueOneTime(Subscription $subscription, string $description, int $amount, Carbon $dueAt): Invoice
    {
        return TenantContext::current()->run((int) $subscription->tenant_id, function () use ($subscription, $description, $amount, $dueAt) {
            [$taxLabel, $taxRate, $taxAmount] = $this->tax($amount);
            $tenant = $subscription->tenant()->first();

            return DB::transaction(function () use ($subscription, $description, $amount, $dueAt, $taxLabel, $taxRate, $taxAmount, $tenant) {
                $now = now();
                $invoice = new Invoice([
                    'subscription_id' => $subscription->id,
                    'kind' => Invoice::KIND_ONE_TIME,
                    'plan_id' => null,
                    'number' => $this->nextNumber($now),
                    'status' => Invoice::OPEN,
                    'billing_cycle' => $subscription->billing_cycle,
                    'period_start' => $now,
                    'period_end' => $now,
                    'issued_at' => $now,
                    'due_at' => $dueAt,
                    'currency' => (string) config('billing.currency', 'IDR'),
                    'subtotal' => $amount,
                    'tax_label' => $taxLabel,
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'total' => $amount + $taxAmount,
                    'seller' => array_map(fn ($v) => $v === null ? null : (string) $v, (array) config('billing.seller', [])),
                    'buyer' => ['name' => $tenant?->name, 'code' => $tenant?->slug],
                ]);
                $invoice->save();

                $invoice->items()->create([
                    'description' => mb_substr($description, 0, 255),
                    'quantity' => 1,
                    'unit_amount' => $amount,
                    'amount' => $amount,
                ]);

                return $invoice;
            });
        });
    }

    /**
     * @return array{0: ?string, 1: float, 2: int}
     */
    public function tax(int $subtotal): array
    {
        $tax = (array) config('billing.tax', []);

        if (! ($tax['enabled'] ?? false) || (float) ($tax['rate'] ?? 0) <= 0) {
            return [null, 0.0, 0];
        }

        $rate = round((float) $tax['rate'], 2);

        return [(string) ($tax['label'] ?? 'Pajak'), $rate, (int) round($subtotal * $rate / 100)];
    }

    /** PREFIX/2026/12/00001, urut per tahun di seluruh Paketpas. */
    public function nextNumber(Carbon $at): string
    {
        $prefix = (string) config('billing.invoice_prefix', 'INV');
        $key = 'invoice-'.$at->year;

        $value = DB::transaction(function () use ($key) {
            DB::table('billing_sequences')->insertOrIgnore(['key' => $key, 'last_value' => 0]);
            DB::table('billing_sequences')->where('key', $key)->lockForUpdate()->first();
            DB::table('billing_sequences')->where('key', $key)->increment('last_value');

            return (int) DB::table('billing_sequences')->where('key', $key)->value('last_value');
        });

        return sprintf('%s/%d/%02d/%05d', $prefix, $at->year, $at->month, $value);
    }
}
