<?php

namespace Tests\Feature\Billing;

use App\Billing\Payments;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Perpindahan status langganan: uji coba, invoice, menunggak, ditangguhkan,
 * lunas, perpanjangan, berhenti, aktif lagi.
 */
class SubscriptionLifecycleTest extends TestCase
{
    use InteractsWithBilling;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.invoice_days_before' => 7, 'billing.grace_days' => 7]);
        $this->travelTo(now()->setDate(2027, 1, 1)->setTime(9, 0));
        $this->tenant = $this->makeTenant('klien-a');
    }

    private function invoices(): \Illuminate\Support\Collection
    {
        return $this->as($this->tenant, fn () => Invoice::query()->orderBy('id')->get());
    }

    private function pay(Invoice $invoice): void
    {
        $payment = app(Payments::class)->submit($invoice, ['reference' => 'TRF-1'], null)->payment;
        app(Payments::class)->confirm($payment, null);
    }

    public function test_trial_then_unpaid_goes_past_due_then_suspended_and_payment_restores(): void
    {
        $sub = $this->subscribe($this->tenant);
        $this->assertSame(Subscription::TRIALING, $sub->status);
        $this->assertTrue($sub->trial_ends_at->equalTo(now()->startOfSecond()->addDays(14)));

        // Belum waktunya invoice.
        $this->assertSame([], $this->advance($this->tenant));
        $this->assertCount(0, $this->invoices());

        // 7 hari sebelum trial habis: invoice terbit, jatuh tempo = akhir trial.
        $this->travel(7)->days();
        $done = $this->advance($this->tenant);
        $this->assertStringStartsWith('invoice ', $done[0]);
        $invoice = $this->invoices()->sole();
        $this->assertSame(Invoice::OPEN, $invoice->status);
        $this->assertSame(250000, $invoice->total);
        $this->assertTrue($invoice->due_at->equalTo($this->sub($this->tenant)->trial_ends_at));
        $this->assertSame(Subscription::TRIALING, $this->sub($this->tenant)->status);

        // Lewat akhir trial: menunggak dengan masa tenggang.
        $this->travel(8)->days();
        $this->assertSame(['past_due'], $this->advance($this->tenant));
        $sub = $this->sub($this->tenant);
        $this->assertSame(Subscription::PAST_DUE, $sub->status);
        $this->assertFalse($sub->isReadOnly());

        // Masa tenggang habis: ditangguhkan (hanya baca).
        $this->travel(7)->days();
        $this->assertSame(['suspended'], $this->advance($this->tenant));
        $this->assertTrue($this->sub($this->tenant)->isReadOnly());

        // Dibayar: aktif lagi dengan periode dari invoice.
        $this->pay($invoice->fresh());
        $sub = $this->sub($this->tenant);
        $this->assertSame(Subscription::ACTIVE, $sub->status);
        $this->assertNull($sub->suspended_at);
        $this->assertTrue($sub->current_period_start->equalTo($invoice->period_start));
        $this->assertTrue($sub->current_period_end->equalTo($invoice->period_start->copy()->addMonthNoOverflow()));
        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);

        $statuses = $this->as($this->tenant, fn () => SubscriptionEvent::query()->orderBy('id')->pluck('to_status')->all());
        $this->assertSame(['trialing', 'past_due', 'suspended', 'active'], $statuses);
    }

    public function test_paying_during_trial_activates_and_active_renews_when_next_invoice_is_paid(): void
    {
        $this->subscribe($this->tenant);
        $this->travel(8)->days();
        $this->advance($this->tenant);
        $this->pay($this->invoices()->sole());

        $sub = $this->sub($this->tenant);
        $this->assertSame(Subscription::ACTIVE, $sub->status);
        $periodEnd = $sub->current_period_end;

        // Mendekati akhir periode: invoice berikutnya terbit dan dibayar lebih awal.
        $this->travelTo($periodEnd->copy()->subDays(5));
        $this->advance($this->tenant);
        $next = $this->invoices()->last();
        $this->assertTrue($next->period_start->equalTo($periodEnd));
        $this->pay($next);

        // Periode tidak melompat sebelum waktunya.
        $this->assertTrue($this->sub($this->tenant)->current_period_end->equalTo($periodEnd));

        $this->travelTo($periodEnd->copy()->addHour());
        $this->assertContains('renewed', $this->advance($this->tenant));
        $sub = $this->sub($this->tenant);
        $this->assertSame(Subscription::ACTIVE, $sub->status);
        $this->assertTrue($sub->current_period_end->equalTo($next->period_end));
    }

    public function test_active_with_unpaid_renewal_goes_past_due(): void
    {
        $this->subscribe($this->tenant);
        $this->travel(8)->days();
        $this->advance($this->tenant);
        $this->pay($this->invoices()->sole());
        $end = $this->sub($this->tenant)->current_period_end;

        $this->travelTo($end->copy()->addMinute());
        $done = $this->advance($this->tenant);
        $this->assertStringStartsWith('invoice ', $done[0]);
        $this->assertSame('past_due', $done[1]);
        $sub = $this->sub($this->tenant);
        $this->assertSame(Subscription::PAST_DUE, $sub->status);
        $this->assertTrue($sub->grace_ends_at->equalTo($end->copy()->addDays(7)));
    }

    public function test_cancel_at_period_end_stops_without_new_invoice_and_keeps_data(): void
    {
        $this->subscribe($this->tenant);
        $this->manager()->cancelAtPeriodEnd($this->sub($this->tenant));

        $this->travel(15)->days();
        $this->assertSame(['cancelled'], $this->advance($this->tenant));
        $this->assertCount(0, $this->invoices());
        $this->assertTrue($this->sub($this->tenant)->isReadOnly());
    }

    public function test_cancel_now_voids_open_invoices_and_reactivate_issues_new_invoice(): void
    {
        $this->subscribe($this->tenant);
        $this->travel(8)->days();
        $this->advance($this->tenant);
        $open = $this->invoices()->sole();

        $this->manager()->cancelNow($this->sub($this->tenant));
        $this->assertSame(Invoice::VOID, $open->fresh()->status);
        $this->assertSame(Subscription::CANCELLED, $this->sub($this->tenant)->status);

        $invoice = $this->manager()->reactivate($this->sub($this->tenant));
        $this->assertSame(Invoice::OPEN, $invoice->status);
        // Tetap hanya baca sampai dibayar.
        $this->assertTrue($this->sub($this->tenant)->isReadOnly());

        $this->pay($invoice);
        $this->assertSame(Subscription::ACTIVE, $this->sub($this->tenant)->status);
        $this->assertFalse($this->sub($this->tenant)->isReadOnly());
    }

    public function test_free_plan_invoices_are_settled_automatically(): void
    {
        $this->subscribe($this->tenant, $this->plan(['price_monthly' => 0, 'price_yearly' => 0]));
        $this->travel(8)->days();
        $this->advance($this->tenant);

        $this->assertSame(Invoice::PAID, $this->invoices()->sole()->status);
        $this->assertSame(Subscription::ACTIVE, $this->sub($this->tenant)->status);
    }

    public function test_change_plan_reissues_open_invoice_with_new_price_and_keeps_old_number(): void
    {
        $this->subscribe($this->tenant);
        $this->travel(8)->days();
        $this->advance($this->tenant);
        $old = $this->invoices()->sole();

        $bigger = $this->plan(['price_monthly' => 500000, 'max_skus' => 9999]);
        $this->manager()->changePlan($this->sub($this->tenant), $bigger, Subscription::CYCLE_MONTHLY);

        $invoices = $this->invoices();
        $this->assertCount(2, $invoices);
        $this->assertSame(Invoice::VOID, $invoices[0]->status);
        $this->assertSame($old->number, $invoices[0]->number);
        $this->assertSame(Invoice::OPEN, $invoices[1]->status);
        $this->assertSame(500000, $invoices[1]->total);
        $this->assertTrue($invoices[1]->period_start->equalTo($old->period_start));
        $this->assertSame($bigger->id, $this->sub($this->tenant)->plan_id);
    }

    public function test_yearly_cycle_and_tax_and_sequential_numbers(): void
    {
        config(['billing.tax' => ['enabled' => true, 'label' => 'PPN', 'rate' => 11], 'billing.invoice_prefix' => 'INV-X']);
        $this->subscribe($this->tenant, null, Subscription::CYCLE_YEARLY);
        $other = $this->makeTenant('klien-b');
        $this->subscribe($other);
        $this->travel(8)->days();
        $this->advance($this->tenant);
        $this->advance($other);

        $a = $this->invoices()->sole();
        $this->assertSame(2500000, $a->subtotal);
        $this->assertSame('PPN', $a->tax_label);
        $this->assertSame(275000, $a->tax_amount);
        $this->assertSame(2775000, $a->total);
        $this->assertTrue($a->period_end->equalTo($a->period_start->copy()->addYearNoOverflow()));
        $this->assertSame('INV-X/2027/01/00001', $a->number);

        $b = $this->as($other, fn () => Invoice::query()->sole());
        $this->assertSame('INV-X/2027/01/00002', $b->number);
        $this->assertSame(27500, $b->tax_amount);
    }

    public function test_billing_run_command_advances_all_and_ignores_cancelled(): void
    {
        $this->subscribe($this->tenant);
        $other = $this->makeTenant('klien-b');
        $this->subscribe($other);
        $this->manager()->cancelNow($this->sub($other));

        $this->travel(8)->days();
        $this->assertSame(0, Artisan::call('billing:run'));
        $this->assertCount(1, $this->invoices());
        $this->assertSame(0, $this->as($other, fn () => Invoice::query()->count()));
    }

    public function test_billing_schedule_is_off_by_default(): void
    {
        Artisan::call('schedule:list');
        $this->assertStringNotContainsString('billing:run', Artisan::output());
    }

    public function test_rejected_transfer_keeps_invoice_open(): void
    {
        $this->subscribe($this->tenant);
        $this->travel(8)->days();
        $this->advance($this->tenant);
        $invoice = $this->invoices()->sole();

        $payment = app(Payments::class)->submit($invoice, ['reference' => 'SALAH'], null)->payment;
        app(Payments::class)->reject($payment, null, 'Tidak ada di mutasi');

        $this->assertSame(Payment::REJECTED, $payment->fresh()->status);
        $this->assertSame(Invoice::OPEN, $invoice->fresh()->status);
        $this->assertSame(Subscription::TRIALING, $this->sub($this->tenant)->status);
    }
}
