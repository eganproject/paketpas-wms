<?php

namespace App\Billing;

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Satu-satunya tempat status langganan berpindah. Setiap perpindahan
 * dicatat di subscription_events.
 *
 *   trialing  -> active (invoice pertama dibayar) | past_due (trial habis, belum bayar)
 *             | cancelled (dibatalkan)
 *   active    -> past_due (periode habis, invoice berikutnya belum dibayar)
 *             | cancelled (berhenti di akhir periode, atau dibatalkan sekarang)
 *   past_due  -> active (dibayar) | suspended (masa tenggang habis) | cancelled
 *   suspended -> active (dibayar) | cancelled
 *   cancelled -> active (invoice baru dari "aktifkan lagi" dibayar)
 *
 * Ditangguhkan dan berhenti = hanya baca. Tidak ada data yang dihapus.
 */
class SubscriptionManager
{
    public function __construct(
        private readonly InvoiceIssuer $issuer,
        private readonly BillingState $state,
    ) {
    }

    public function startTrial(Tenant $tenant, Plan $plan, string $cycle, ?User $by = null): Subscription
    {
        $this->assertCycle($cycle);

        return $this->asTenant($tenant->id, function () use ($tenant, $plan, $cycle, $by) {
            if (Subscription::query()->exists()) {
                throw new LogicException("Klien {$tenant->name} sudah punya langganan.");
            }

            $subscription = new Subscription(['plan_id' => $plan->id, 'billing_cycle' => $cycle]);
            $subscription->status = Subscription::TRIALING;
            $subscription->trial_ends_at = $this->now()->addDays($plan->trialDays());
            $subscription->save();

            $this->log($subscription, null, Subscription::TRIALING, "Mulai uji coba paket {$plan->name}", $by);

            return $subscription;
        });
    }

    /**
     * Ganti paket. Batas paket baru berlaku saat ini juga; harganya dipakai
     * mulai invoice berikutnya (tanpa prorata). Invoice terbuka yang belum
     * dibayar (dan belum ada konfirmasi transfer) dibatalkan lalu
     * diterbitkan ulang dengan harga paket baru.
     */
    public function changePlan(Subscription $subscription, Plan $plan, string $cycle, ?User $by = null): Subscription
    {
        $this->assertCycle($cycle);

        return $this->asTenant($subscription->tenant_id, function () use ($subscription, $plan, $cycle, $by) {
            $old = $subscription->plan()->value('name');
            $subscription->forceFill(['plan_id' => $plan->id, 'billing_cycle' => $cycle])->save();

            $reissue = Invoice::query()
                ->where('subscription_id', $subscription->id)
                ->where('kind', Invoice::KIND_SUBSCRIPTION)
                ->where('status', Invoice::OPEN)
                ->whereDoesntHave('payments', fn ($q) => $q->where('status', \App\Models\Payment::PENDING))
                ->get();

            foreach ($reissue as $invoice) {
                $this->void($invoice, 'Diganti karena paket berubah');
                $this->issuer->issue($subscription->fresh(), $invoice->period_start, $invoice->due_at);
            }

            $this->log($subscription, $subscription->status, $subscription->status, "Ganti paket {$old} -> {$plan->name} (".Subscription::CYCLES[$cycle].')', $by);

            return $subscription->refresh();
        });
    }

    /** Berhenti di akhir periode berjalan (atau akhir trial). */
    public function cancelAtPeriodEnd(Subscription $subscription, ?User $by = null): Subscription
    {
        return $this->asTenant($subscription->tenant_id, function () use ($subscription, $by) {
            $subscription->forceFill(['cancel_at_period_end' => true])->save();
            $this->log($subscription, $subscription->status, $subscription->status, 'Dijadwalkan berhenti di akhir periode', $by);

            return $subscription;
        });
    }

    public function undoCancel(Subscription $subscription, ?User $by = null): Subscription
    {
        return $this->asTenant($subscription->tenant_id, function () use ($subscription, $by) {
            $subscription->forceFill(['cancel_at_period_end' => false])->save();
            $this->log($subscription, $subscription->status, $subscription->status, 'Batal berhenti', $by);

            return $subscription;
        });
    }

    /**
     * Berhenti sekarang. Invoice langganan yang terbuka dibatalkan; invoice
     * sekali bayar (biaya implementasi) tetap terbuka karena pekerjaannya
     * sudah/sedang dilakukan. Data tetap ada (hanya baca).
     */
    public function cancelNow(Subscription $subscription, ?User $by = null, string $reason = 'Dihentikan admin platform'): Subscription
    {
        return $this->asTenant($subscription->tenant_id, function () use ($subscription, $by, $reason) {
            if ($subscription->status === Subscription::CANCELLED) {
                return $subscription;
            }

            Invoice::query()->where('subscription_id', $subscription->id)->where('status', Invoice::OPEN)
                ->where('kind', Invoice::KIND_SUBSCRIPTION)
                ->get()->each(fn (Invoice $invoice) => $this->void($invoice, 'Langganan berhenti'));

            $subscription->forceFill(['cancelled_at' => now(), 'cancel_at_period_end' => false])->save();

            return $this->transition($subscription, Subscription::CANCELLED, $reason, $by);
        });
    }

    /**
     * Langganan yang berhenti dibuka lagi: terbitkan invoice periode baru
     * mulai sekarang. Tetap hanya baca sampai invoice itu dibayar.
     */
    public function reactivate(Subscription $subscription, ?User $by = null): Invoice
    {
        if ($subscription->status !== Subscription::CANCELLED) {
            throw new LogicException('Hanya langganan yang berhenti yang bisa diaktifkan lagi.');
        }

        return $this->asTenant($subscription->tenant_id, function () use ($subscription, $by) {
            $start = $this->now();
            $invoice = $this->issuer->issue($subscription, $start, $start->copy()->addDays((int) config('billing.grace_days', 7)));
            $this->log($subscription, $subscription->status, $subscription->status, "Diaktifkan lagi, menunggu pembayaran invoice {$invoice->number}", $by);
            $this->settleFree($invoice, $by);

            return $invoice->refresh();
        });
    }

    /**
     * Invoice dibayar: langganan aktif lagi. Periode berjalan hanya
     * dipindah bila langganan belum aktif; langganan aktif yang membayar
     * periode berikutnya lebih awal digulirkan di akhir periode (advance()).
     */
    public function invoicePaid(Invoice $invoice, ?User $by = null): Invoice
    {
        return $this->asTenant($invoice->tenant_id, function () use ($invoice, $by) {
            return DB::transaction(function () use ($invoice, $by) {
                $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);

                if ($invoice->status !== Invoice::OPEN) {
                    throw new LogicException("Invoice {$invoice->number} tidak terbuka ({$invoice->statusLabel()}).");
                }

                $invoice->forceFill(['status' => Invoice::PAID, 'paid_at' => now()])->save();

                // Sekali bayar (implementasi): lunas saja, langganan tidak berubah.
                if ($invoice->isOneTime()) {
                    return $invoice;
                }

                $subscription = $invoice->subscription()->firstOrFail();
                $this->startContract($subscription, $invoice);

                if ($subscription->status !== Subscription::ACTIVE) {
                    $subscription->forceFill([
                        'current_period_start' => $invoice->period_start,
                        'current_period_end' => $invoice->period_end,
                        'grace_ends_at' => null,
                        'suspended_at' => null,
                        'cancelled_at' => null,
                    ])->save();

                    $this->transition($subscription, Subscription::ACTIVE, "Invoice {$invoice->number} lunas", $by);
                }

                return $invoice;
            });
        });
    }

    /**
     * Kontrak sewa minimal mulai saat invoice langganan berbayar pertama
     * lunas, bila admin platform belum mengisinya sendiri. Invoice gratis
     * (total 0) tidak memulai kontrak.
     */
    private function startContract(Subscription $subscription, Invoice $invoice): void
    {
        if ($invoice->total <= 0) {
            return;
        }

        Tenant::query()->whereKey($subscription->tenant_id)->whereNull('contract_started_on')
            ->update(['contract_started_on' => $invoice->period_start->toDateString()]);
    }

    public function void(Invoice $invoice, string $reason = 'Dibatalkan'): Invoice
    {
        if ($invoice->status !== Invoice::OPEN) {
            throw new LogicException("Hanya invoice terbuka yang bisa dibatalkan.");
        }

        return $this->asTenant($invoice->tenant_id, function () use ($invoice) {
            $invoice->forceFill(['status' => Invoice::VOID, 'voided_at' => now()])->save();
            $invoice->payments()->where('status', \App\Models\Payment::PENDING)
                ->update(['status' => \App\Models\Payment::REJECTED, 'review_note' => 'Invoice dibatalkan', 'reviewed_at' => now()]);

            return $invoice;
        });
    }

    /**
     * Satu langkah harian untuk satu langganan: terbitkan invoice, gulirkan
     * periode, tandai menunggak, tangguhkan, atau hentikan.
     *
     * @return list<string> apa saja yang terjadi
     */
    public function advance(Subscription $subscription, ?Carbon $now = null): array
    {
        $now ??= $this->now();

        return $this->asTenant($subscription->tenant_id, function () use ($subscription, $now) {
            $done = [];
            $daysBefore = (int) config('billing.invoice_days_before', 7);
            $grace = (int) config('billing.grace_days', 7);

            // Paling banyak beberapa putaran: cukup untuk mengejar jadwal
            // yang terlewat beberapa hari tanpa risiko berputar terus.
            for ($i = 0; $i < 5; $i++) {
                $subscription->refresh();
                $before = count($done);

                switch ($subscription->status) {
                    case Subscription::TRIALING:
                        $end = $subscription->trial_ends_at;

                        if ($subscription->cancel_at_period_end) {
                            if ($now->gte($end)) {
                                $subscription->forceFill(['cancelled_at' => $now, 'cancel_at_period_end' => false])->save();
                                $this->transition($subscription, Subscription::CANCELLED, 'Uji coba selesai, berhenti sesuai jadwal');
                                $done[] = 'cancelled';
                            }
                            break;
                        }

                        if ($now->gte($end->copy()->subDays($daysBefore)) && ! $this->issuer->existing($subscription, $end)) {
                            $invoice = $this->issuer->issue($subscription, $end, $end);
                            $done[] = 'invoice '.$invoice->number;
                            $this->settleFree($invoice);
                        } elseif ($now->gte($end) && ! $this->paid($subscription, $end)) {
                            $subscription->forceFill(['grace_ends_at' => $end->copy()->addDays($grace)])->save();
                            $this->transition($subscription, Subscription::PAST_DUE, 'Uji coba habis, invoice belum dibayar');
                            $done[] = 'past_due';
                        }
                        break;

                    case Subscription::ACTIVE:
                        $end = $subscription->current_period_end;

                        if ($now->lt($end) && ! $now->gte($end->copy()->subDays($daysBefore))) {
                            break;
                        }

                        if ($subscription->cancel_at_period_end) {
                            if ($now->gte($end)) {
                                $subscription->forceFill(['cancelled_at' => $now, 'cancel_at_period_end' => false])->save();
                                $this->transition($subscription, Subscription::CANCELLED, 'Berhenti di akhir periode sesuai jadwal');
                                $done[] = 'cancelled';
                            }
                            break;
                        }

                        $next = $this->issuer->existing($subscription, $end);

                        if ($next === null) {
                            $invoice = $this->issuer->issue($subscription, $end, $end);
                            $done[] = 'invoice '.$invoice->number;
                            $this->settleFree($invoice);
                            break;
                        }

                        if ($now->lt($end)) {
                            break;
                        }

                        if ($next->status === Invoice::PAID) {
                            $subscription->forceFill([
                                'current_period_start' => $next->period_start,
                                'current_period_end' => $next->period_end,
                            ])->save();
                            $this->log($subscription, Subscription::ACTIVE, Subscription::ACTIVE, "Periode baru dari invoice {$next->number}");
                            $done[] = 'renewed';
                        } else {
                            $subscription->forceFill(['grace_ends_at' => $end->copy()->addDays($grace)])->save();
                            $this->transition($subscription, Subscription::PAST_DUE, "Invoice {$next->number} lewat jatuh tempo");
                            $done[] = 'past_due';
                        }
                        break;

                    case Subscription::PAST_DUE:
                        if ($subscription->grace_ends_at !== null && $now->gte($subscription->grace_ends_at)) {
                            $subscription->forceFill(['suspended_at' => $now])->save();
                            $this->transition($subscription, Subscription::SUSPENDED, 'Masa tenggang habis, ditangguhkan (hanya baca)');
                            $done[] = 'suspended';
                        }
                        break;
                }

                if (count($done) === $before) {
                    break;
                }
            }

            return $done;
        });
    }

    public function transition(Subscription $subscription, string $to, string $reason, ?User $by = null): Subscription
    {
        $from = $subscription->status;
        $subscription->status = $to;
        $subscription->save();
        $this->log($subscription, $from, $to, $reason, $by);

        return $subscription;
    }

    /** Paket gratis (total 0) langsung lunas. */
    private function settleFree(Invoice $invoice, ?User $by = null): void
    {
        if ($invoice->total === 0 && $invoice->status === Invoice::OPEN) {
            $this->invoicePaid($invoice, $by);
        }
    }

    private function paid(Subscription $subscription, Carbon $periodStart): bool
    {
        return $this->issuer->existing($subscription, $periodStart)?->status === Invoice::PAID;
    }

    private function log(Subscription $subscription, ?string $from, string $to, string $reason, ?User $by = null): void
    {
        SubscriptionEvent::query()->create([
            'subscription_id' => $subscription->id,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => mb_substr($reason, 0, 255),
            'user_id' => $by?->id,
        ]);
        $this->state->forget($subscription->tenant_id);
    }

    private function assertCycle(string $cycle): void
    {
        if (! array_key_exists($cycle, Subscription::CYCLES)) {
            throw new LogicException("Siklus tagihan tidak dikenal: {$cycle}");
        }
    }

    private function now(): Carbon
    {
        return now()->startOfSecond();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function asTenant(int|string $tenantId, callable $callback): mixed
    {
        return TenantContext::current()->run((int) $tenantId, $callback);
    }
}
