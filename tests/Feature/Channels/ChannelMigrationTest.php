<?php

namespace Tests\Feature\Channels;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ChannelMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_channel_migrations_roll_back_and_reapply_cleanly(): void
    {
        $tables = 'database/migrations/2026_12_15_000004_create_channel_tables.php';
        $returns = 'database/migrations/2026_12_15_000005_create_channel_returns_table.php';
        $pricing = 'database/migrations/2026_12_15_000006_create_channel_pricing_tables.php';
        $allocations = 'database/migrations/2026_12_15_000008_create_channel_stock_allocations.php';
        $profit = 'database/migrations/2026_12_15_000009_add_order_profit_columns.php';
        $studio = 'database/migrations/2027_01_07_000001_create_listing_studio_and_settlements.php';
        $claims = 'database/migrations/2027_01_08_000020_create_marketplace_claims.php';

        // Urutan sama seperti migrate:rollback biasa: yang terbaru dulu.
        Artisan::call('migrate:rollback', ['--path' => $claims, '--force' => true]);
        $this->assertFalse(Schema::hasTable('marketplace_claims'));

        Artisan::call('migrate:rollback', ['--path' => $studio, '--force' => true]);
        $this->assertFalse(Schema::hasTable('channel_payouts'));
        $this->assertFalse(Schema::hasColumn('channel_orders', 'payout_amount'));

        Artisan::call('migrate:rollback', ['--path' => $profit, '--force' => true]);
        $this->assertFalse(Schema::hasColumn('channel_orders', 'settlement_amount'));
        $this->assertFalse(Schema::hasColumn('channel_orders', 'manual_fee_amount'));
        $this->assertFalse(Schema::hasColumn('channel_order_items', 'unit_cost'));

        Artisan::call('migrate:rollback', ['--path' => $allocations, '--force' => true]);
        $this->assertFalse(Schema::hasTable('channel_stock_allocations'));
        $this->assertFalse(Schema::hasColumn('channel_accounts', 'stock_allocation_mode'));

        Artisan::call('migrate:rollback', ['--path' => $pricing, '--force' => true]);
        foreach (['channel_price_rules', 'channel_price_overrides', 'channel_price_changes', 'channel_price_pushes'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} masih ada setelah rollback.");
        }
        $this->assertFalse(Schema::hasColumn('products', 'base_price'));
        $this->assertFalse(Schema::hasColumn('channel_listings', 'price_pushed'));
        $this->assertFalse(Schema::hasColumn('channel_accounts', 'price_push_enabled'));
        $this->assertTrue(Schema::hasColumn('products', 'cost'));

        Artisan::call('migrate:rollback', ['--path' => $returns, '--force' => true]);
        $this->assertFalse(Schema::hasTable('channel_returns'));
        $this->assertFalse(Schema::hasColumn('channel_accounts', 'returns_synced_until'));

        Artisan::call('migrate:rollback', ['--path' => $tables, '--force' => true]);
        foreach (['channel_accounts', 'channel_listings', 'channel_orders', 'channel_order_items', 'channel_stock_syncs', 'channel_sync_runs', 'channel_webhook_events'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} masih ada setelah rollback.");
        }
        $this->assertTrue(Schema::hasTable('products'));
        $this->assertTrue(Schema::hasTable('return_receipts'));

        Artisan::call('migrate', ['--path' => $tables, '--force' => true]);
        Artisan::call('migrate', ['--path' => $returns, '--force' => true]);
        Artisan::call('migrate', ['--path' => $pricing, '--force' => true]);
        Artisan::call('migrate', ['--path' => $allocations, '--force' => true]);
        Artisan::call('migrate', ['--path' => $profit, '--force' => true]);
        Artisan::call('migrate', ['--path' => $studio, '--force' => true]);
        Artisan::call('migrate', ['--path' => $claims, '--force' => true]);
        $this->assertTrue(Schema::hasTable('marketplace_claim_attachments'));
        $this->assertTrue(Schema::hasTable('listing_publications'));
        $this->assertTrue(Schema::hasTable('channel_stock_allocations'));
        $this->assertTrue(Schema::hasColumn('channel_accounts', 'stock_allocation_value'));
        $this->assertTrue(Schema::hasColumn('channel_orders', 'finance_synced_at'));
        $this->assertTrue(Schema::hasColumn('channel_order_items', 'unit_cost'));
        $this->assertTrue(Schema::hasTable('channel_accounts'));
        $this->assertTrue(Schema::hasTable('channel_returns'));
        $this->assertTrue(Schema::hasColumn('channel_accounts', 'returns_synced_until'));
        $this->assertTrue(Schema::hasTable('channel_price_rules'));
        $this->assertTrue(Schema::hasColumn('products', 'base_price'));
        $this->assertTrue(Schema::hasColumn('channel_accounts', 'price_push_enabled'));
    }
}
