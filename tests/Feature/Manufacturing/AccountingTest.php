<?php

namespace Tests\Feature\Manufacturing;

use App\Accounting\JournalPoster;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Services\StockService;

class AccountingTest extends ManufacturingTestCase
{
    public function test_pages_render(): void
    {
        $material = $this->material();
        $this->openingStock($material, 10, 1000);
        $journal = JournalEntry::firstOrFail();

        foreach ([
            route('admin.accounts.index'),
            route('admin.accounts.show', Account::where('system_key', 'inventory_materials')->first()),
            route('admin.journals.index'),
            route('admin.journals.create'),
            route('admin.journals.show', $journal),
            route('admin.financial-reports.trial-balance'),
            route('admin.financial-reports.profit-loss'),
            route('admin.financial-reports.balance-sheet'),
        ] as $page) {
            $this->get($page)->assertOk();
        }
    }

    public function test_manual_journal_must_balance_and_can_be_voided(): void
    {
        $this->get(route('admin.journals.create'))->assertOk();
        $cash = Account::where('system_key', 'cash')->first();
        $equity = Account::where('system_key', 'owner_equity')->first();

        $this->post(route('admin.journals.store'), [
            'date' => today()->toDateString(),
            'description' => 'Setoran modal',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 1000000],
                ['account_id' => $equity->id, 'credit' => 900000],
            ],
        ])->assertSessionHasErrors('lines');

        $this->post(route('admin.journals.store'), [
            'date' => today()->toDateString(),
            'description' => 'Setoran modal',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 1000000],
                ['account_id' => $equity->id, 'credit' => 1000000],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1000000.0, $this->balance('cash'));

        $journal = JournalEntry::where('is_manual', true)->firstOrFail();
        $this->post(route('admin.journals.void', $journal))->assertSessionHasNoErrors();

        $balances = app(\App\Accounting\Ledger::class)->balances(null, null)->keyBy('system_key');
        $this->assertSame(0.0, $balances['cash']['balance']);
    }

    public function test_sales_and_cogs_flow_into_profit_and_loss_and_balance_sheet_balances(): void
    {
        $product = $this->product('KAOS-01', 40000);

        // Stok masuk lewat penyesuaian, lalu dijual manual 3 pcs @100.000.
        $adjustment = StockAdjustment::create([
            'code' => StockAdjustment::nextCode(), 'date' => today()->toDateString(), 'reason' => 'Stok awal', 'status' => StockAdjustment::STATUS_DRAFT,
        ]);
        $adjustment->items()->create(['product_id' => $product->id, 'system_quantity' => 0, 'actual_quantity' => 10]);
        app(StockService::class)->postAdjustment($adjustment->fresh());

        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => today()->toDateString(), 'type' => Outbound::TYPE_REGULAR,
            'status' => Outbound::STATUS_DRAFT, 'sale_amount' => 300000, 'recipient' => 'Toko A',
        ]);
        $outbound->items()->create(['product_id' => $product->id, 'quantity' => 3]);
        app(StockService::class)->postOutbound($outbound->fresh());

        $this->assertSame(280000.0, $this->balance('inventory_goods'));
        $this->assertSame(120000.0, $this->balance('cogs'));
        $this->assertSame(300000.0, $this->balance('sales'));
        $this->assertSame(300000.0, $this->balance('receivable'));
        $this->assertJournalsBalanced();

        // Penjualan 300.000 - HPP 120.000; stok yang ditambah lewat penyesuaian
        // (400.000) tercatat sebagai selisih persediaan (mengurangi beban).
        $pl = $this->get(route('admin.financial-reports.profit-loss'))->assertOk();
        $this->assertSame(300000.0, (float) $pl->viewData('total_revenue'));
        $this->assertSame(580000.0, (float) $pl->viewData('net_income'));

        $sheet = $this->get(route('admin.financial-reports.balance-sheet'))->assertOk();
        $difference = $sheet->viewData('difference');
        $this->assertSame(0.0, (float) $difference);
    }

    public function test_journal_poster_contract_for_other_modules(): void
    {
        $poster = app(JournalPoster::class);
        $source = Product::create(['sku' => 'X', 'name' => 'X', 'unit' => 'pcs']);

        $entry = $poster->post($source, today(), 'Gaji Desember', [
            ['account' => 'salary_expense', 'debit' => 1000000],
            ['account' => 'pph21_payable', 'credit' => 50000],
            ['account' => 'payroll_deductions_payable', 'credit' => 50000],
            ['account' => 'salaries_payable', 'credit' => 900000],
        ], 'accrual');

        $this->assertNotNull($entry);
        $this->assertSame(1000000.0, $entry->total);

        // Idempoten: posting ulang mengganti, bukan menumpuk.
        $poster->post($source, today(), 'Gaji Desember', [
            ['account' => 'salary_expense', 'debit' => 1200000],
            ['account' => 'salaries_payable', 'credit' => 1200000],
        ], 'accrual');
        $this->assertSame(1, JournalEntry::where('purpose', 'accrual')->count());
        $this->assertSame(1200000.0, $this->balance('salary_expense'));

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $poster->post($source, today(), 'Salah', [
            ['account' => 'salary_expense', 'debit' => 100],
            ['account' => 'cash', 'credit' => 50],
        ], 'bad');
    }

    public function test_no_journals_when_accounting_module_is_off_and_rebuild_catches_up(): void
    {
        \App\Models\Tenant::whereKey(1)->update(['module_overrides' => json_encode(['accounting' => false])]);
        app(\App\Billing\ModuleAccess::class)->forget();

        $material = $this->material();
        $this->openingStock($material, 10, 1000);

        $this->assertSame(0, JournalEntry::count());
        $this->get(route('admin.journals.index'))->assertForbidden();

        \App\Models\Tenant::whereKey(1)->update(['module_overrides' => json_encode(['accounting' => true])]);
        app(\App\Billing\ModuleAccess::class)->forget();

        $this->post(route('admin.journals.rebuild'))->assertSessionHasNoErrors();
        $this->assertSame(10000.0, $this->balance('inventory_materials'));
        $this->assertJournalsBalanced();
    }

    public function test_system_account_type_is_locked(): void
    {
        $this->get(route('admin.accounts.index'))->assertOk();
        $cash = Account::where('system_key', 'cash')->first();

        $this->put(route('admin.accounts.update', $cash), ['code' => '1-1101', 'name' => 'Bank BCA', 'type' => 'expense'])
            ->assertSessionHasNoErrors();

        $cash->refresh();
        $this->assertSame('Bank BCA', $cash->name);
        $this->assertSame('asset', $cash->type);
    }
}
