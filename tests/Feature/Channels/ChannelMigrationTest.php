<?php

namespace Tests\Feature\Channels;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ChannelMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_channel_migration_rolls_back_and_reapplies_cleanly(): void
    {
        $path = 'database/migrations/2026_12_15_000004_create_channel_tables.php';

        Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]);
        foreach (['channel_accounts', 'channel_listings', 'channel_orders', 'channel_order_items', 'channel_stock_syncs', 'channel_sync_runs', 'channel_webhook_events'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} masih ada setelah rollback.");
        }
        $this->assertTrue(Schema::hasTable('products'));

        Artisan::call('migrate', ['--path' => $path, '--force' => true]);
        $this->assertTrue(Schema::hasTable('channel_accounts'));
    }
}
