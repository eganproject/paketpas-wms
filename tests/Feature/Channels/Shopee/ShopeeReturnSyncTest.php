<?php

namespace Tests\Feature\Channels\Shopee;

use App\Jobs\Channels\PullChannelReturns;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelReturn;
use App\Models\ChannelSyncRun;
use App\Models\ReturnReceipt;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Retur Shopee → dokumen "Penerimaan Retur" draf di gudang. Alur gudang
 * (scan resi, periksa kondisi, ajukan, setujui) tetap sama; stok tidak
 * berubah sebelum disetujui.
 */
class ShopeeReturnSyncTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithShopee;
    use RefreshDatabase;

    private ChannelAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopee();
        $this->account = $this->shopeeAccount();
    }

    /** @param  array<string, mixed>  $extra */
    private function returnRow(string $sn, array $extra = []): array
    {
        return $extra + [
            'return_sn' => $sn, 'order_sn' => 'SN-'.$sn, 'status' => 'REQUESTED', 'reason' => 'ITEM_DAMAGED',
            'needs_logistics' => true, 'tracking_number' => 'RTR-'.$sn, 'refund_amount' => 50000,
            'create_time' => now()->subDay()->getTimestamp(), 'update_time' => now()->getTimestamp(),
            'item' => [['item_id' => 9001, 'model_id' => 55, 'variation_sku' => 'SHP-KAOS', 'amount' => 2]],
        ];
    }

    private function listReturns(array ...$rows): void
    {
        $this->shopee('/api/v2/returns/get_return_list', ['response' => ['return' => $rows, 'more' => false]]);
    }

    private function pull(?ChannelAccount $account = null, int $tenantId = 1): void
    {
        $account ??= $this->account;
        (new PullChannelReturns($tenantId, $account->id))->handle();
        $this->travel(2)->minutes();
    }

    public function test_a_shipped_back_return_becomes_a_draft_return_document_with_the_mapped_items(): void
    {
        $product = $this->product('KAOS-HITAM', 5);
        $this->listing($this->account, '9001', $product, '55');
        $this->listReturns($this->returnRow('R1'));

        $this->pull();

        $return = ChannelReturn::firstOrFail();
        $this->assertSame(ChannelReturn::LINK_LINKED, $return->link_status);
        $receipt = $return->returnReceipt()->with('items')->firstOrFail();

        $this->assertSame(ReturnReceipt::TYPE_MARKETPLACE, $receipt->type);
        $this->assertSame(ReturnReceipt::STATUS_DRAFT, $receipt->status);
        // Isian "semua layak jual" hanya tebakan: kondisinya wajib diperiksa dulu.
        $this->assertTrue($receipt->condition_pending);
        $this->assertContains('Kondisi barang belum diperiksa. Periksa tiap barang (layak jual, karantina, atau hilang) di Stasiun Retur atau lewat Ubah dokumen.', $receipt->load('items')->postingBlockers());
        $this->assertSame('Shopee', $receipt->marketplace);
        $this->assertSame('RTR-R1', $receipt->tracking_number);
        $this->assertSame('SN-R1', $receipt->reference);
        $this->assertSame('Barang rusak', $receipt->reason);
        $this->assertStringContainsString('R1', $receipt->note);
        $this->assertNull($receipt->resi_verified_at);
        $this->assertSame([[$product->id, 2, 2, 0]], $receipt->items->map(fn ($i) => [$i->product_id, $i->quantity, $i->good_quantity, $i->damaged_quantity])->all());

        // Stok belum berubah: dokumen masih harus discan dan disetujui gudang.
        $this->assertSame(5, $product->refresh()->stock);
        $this->assertContains('Resi retur belum discan dan diverifikasi.', $receipt->postingBlockers());

        $run = ChannelSyncRun::where('operation', 'returns_pull')->firstOrFail();
        $this->assertSame('success', $run->status);
        $this->assertNotNull($this->account->refresh()->returns_synced_until);
    }

    public function test_a_second_pull_does_not_create_a_second_document(): void
    {
        $this->listing($this->account, '9001', $this->product('KAOS-HITAM'), '55');
        $this->listReturns($this->returnRow('R1'));

        $this->pull();
        $this->pull();

        $this->assertSame(1, ChannelReturn::count());
        $this->assertSame(1, ReturnReceipt::count());
    }

    public function test_a_return_without_tracking_waits_and_is_linked_once_shopee_has_the_return_resi(): void
    {
        $this->listing($this->account, '9001', $this->product('KAOS-HITAM'), '55');
        $this->listReturns($this->returnRow('R2', ['tracking_number' => '']));
        $this->shopee('/api/v2/returns/get_return_detail', ['response' => $this->returnRow('R2', ['tracking_number' => 'RTR-BARU'])]);

        $this->pull();

        $this->assertSame(ChannelReturn::LINK_WAITING, ChannelReturn::firstOrFail()->link_status);
        $this->assertSame(0, ReturnReceipt::count());
        $this->assertSame([], $this->shopeeCalls('/api/v2/returns/get_return_detail'));

        // Daftar retur hanya menyaring waktu pengajuan; retur lama dicek lewat detail.
        $this->shopeeRoutes['/api/v2/returns/get_return_list'] = [['response' => ['return' => [], 'more' => false]]];
        $this->travel(31)->minutes();
        $this->pull();

        $return = ChannelReturn::firstOrFail();
        $this->assertSame(ChannelReturn::LINK_LINKED, $return->link_status);
        $this->assertSame('RTR-BARU', $return->returnReceipt->tracking_number);
        $this->assertCount(1, $this->shopeeCalls('/api/v2/returns/get_return_detail'));
    }

    public function test_unmapped_items_wait_for_sku_mapping_and_the_mapping_page_creates_the_document(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $listing = ChannelListing::create([
            'channel_account_id' => $this->account->id, 'external_product_id' => '9001', 'external_variant_id' => '55',
            'external_sku' => 'SHP-KAOS', 'title' => 'Kaos',
        ]);
        $product = $this->product('KAOS-HITAM');
        $this->listReturns($this->returnRow('R3'));

        $this->pull();

        $return = ChannelReturn::firstOrFail();
        $this->assertSame(ChannelReturn::LINK_NEEDS_MAPPING, $return->link_status);
        $this->assertStringContainsString('SHP-KAOS', $return->link_note);
        $this->assertSame(0, ReturnReceipt::count());

        $this->actingAs($admin)
            ->put(route('admin.channels.listings.update', $listing), ['sku' => 'KAOS-HITAM'])
            ->assertSessionHasNoErrors();

        $return->refresh();
        $this->assertSame(ChannelReturn::LINK_LINKED, $return->link_status);
        $this->assertSame($product->id, $return->returnReceipt->items()->value('product_id'));

        $this->actingAs($admin)->get(route('admin.channels.returns.index'))
            ->assertOk()->assertSee('R3')->assertSee($return->returnReceipt->code);
    }

    public function test_refund_only_and_cancelled_returns_get_no_document(): void
    {
        $this->listing($this->account, '9001', $this->product('KAOS-HITAM'), '55');
        $this->listReturns(
            $this->returnRow('R4', ['needs_logistics' => false]),
            $this->returnRow('R5', ['status' => 'CANCELLED']),
        );

        $this->pull();

        $this->assertSame([ChannelReturn::LINK_NOT_NEEDED, ChannelReturn::LINK_NOT_NEEDED], ChannelReturn::orderBy('id')->pluck('link_status')->all());
        $this->assertSame(0, ReturnReceipt::count());
    }

    public function test_an_existing_warehouse_document_for_the_same_resi_is_linked_instead_of_duplicated(): void
    {
        $this->listing($this->account, '9001', $this->product('KAOS-HITAM'), '55');
        $existing = ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(), 'date' => now()->toDateString(), 'type' => ReturnReceipt::TYPE_MARKETPLACE,
            'sender' => 'Pembeli', 'tracking_number' => 'RTR-R6', 'status' => ReturnReceipt::STATUS_DRAFT,
        ]);
        $this->listReturns($this->returnRow('R6'));

        $this->pull();

        $this->assertSame(1, ReturnReceipt::count());
        $this->assertSame($existing->id, ChannelReturn::firstOrFail()->return_receipt_id);
    }

    public function test_a_bundle_listing_comes_back_as_its_component_items(): void
    {
        $this->product('KAOS-A');
        $this->product('KAOS-B');
        $bundle = $this->bundle('PAKET-KAOS', ['KAOS-A' => 1, 'KAOS-B' => 2]);
        $this->listing($this->account, '9001', $bundle, '55');
        $this->listReturns($this->returnRow('R7'));

        $this->pull();

        $items = ChannelReturn::firstOrFail()->returnReceipt->items()->with('product')->get()
            ->mapWithKeys(fn ($i) => [$i->product->sku => $i->quantity])->sort()->all();
        $this->assertSame(['KAOS-A' => 2, 'KAOS-B' => 4], $items);
    }

    public function test_a_document_deleted_by_the_warehouse_is_not_recreated(): void
    {
        $this->listing($this->account, '9001', $this->product('KAOS-HITAM'), '55');
        $this->listReturns($this->returnRow('R8'));
        $this->pull();

        ChannelReturn::firstOrFail()->returnReceipt->delete();
        $this->pull();

        $this->assertSame(ChannelReturn::LINK_DISMISSED, ChannelReturn::firstOrFail()->link_status);
        $this->assertSame(0, ReturnReceipt::count());
    }

    public function test_scanning_the_return_resi_at_the_station_opens_the_prepared_document_and_verifies_it(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->listing($this->account, '9001', $this->product('KAOS-HITAM'), '55');
        $this->listReturns($this->returnRow('R9'));
        $this->pull();
        $receipt = ChannelReturn::firstOrFail()->returnReceipt;

        $this->actingAs($admin)
            ->postJson(route('admin.returns.marketplace.store'), ['code' => ' rtr-r9 '])
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('return.id', $receipt->id)
            ->assertJsonPath('items.0.sku', 'KAOS-HITAM')
            ->assertJsonPath('items.0.quantity', 2);

        $this->assertNotNull($receipt->refresh()->resi_verified_at);
        $this->assertSame(1, ReturnReceipt::count());

        $receipt->forceFill(['status' => ReturnReceipt::STATUS_POSTED])->save();
        $this->actingAs($admin)
            ->postJson(route('admin.returns.marketplace.store'), ['code' => 'RTR-R9'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    public function test_returns_of_another_tenants_shop_stay_in_that_tenant(): void
    {
        $tenantB = Tenant::create(['name' => 'Klien B', 'slug' => 'klien-b']);
        // Klien A punya dokumen dengan resi yang sama: tidak boleh tertaut ke retur klien B.
        ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(), 'date' => now()->toDateString(), 'type' => ReturnReceipt::TYPE_MARKETPLACE,
            'sender' => 'Pembeli', 'tracking_number' => 'RTR-RB', 'status' => ReturnReceipt::STATUS_DRAFT,
        ]);

        $shopB = $this->as($tenantB, function () {
            $shop = $this->shopeeAccount('700002');
            $this->listing($shop, '9001', $this->product('KAOS-HITAM'), '55');

            return $shop;
        });
        $this->listReturns($this->returnRow('RB'));

        app(TenantContext::class)->setFallback(null);
        (new PullChannelReturns($tenantB->id, $shopB->id))->handle();

        $rows = DB::table('channel_returns')->get();
        $this->assertCount(1, $rows);
        $this->assertSame($tenantB->id, (int) $rows[0]->tenant_id);

        $receipts = DB::table('return_receipts')->orderBy('id')->get();
        $this->assertCount(2, $receipts);
        $this->assertSame([1, $tenantB->id], $receipts->pluck('tenant_id')->map(fn ($t) => (int) $t)->all());
        $this->assertSame((int) $receipts[1]->id, (int) $rows[0]->return_receipt_id);
        // Nomor dokumen dihitung per klien.
        $this->assertSame($receipts[0]->code, $receipts[1]->code);
    }

    public function test_the_scheduler_queues_return_pulls_only_for_shops_with_order_sync_on(): void
    {
        Queue::fake();
        $off = $this->shopeeAccount('700009', ['order_sync_enabled' => false]);

        $this->artisan('channels:dispatch')->assertSuccessful();

        Queue::assertPushed(PullChannelReturns::class, fn ($job) => $job->accountId === $this->account->id && $job->tenantId === 1);
        Queue::assertNotPushed(PullChannelReturns::class, fn ($job) => $job->accountId === $off->id);

        // Sudah jalan barusan: tidak diantrekan lagi sebelum channels.returns.pull_minutes.
        ChannelSyncRun::create(['channel_account_id' => $this->account->id, 'operation' => 'returns_pull', 'trigger' => 'schedule', 'status' => 'success', 'started_at' => now()]);
        Queue::fake();
        $this->artisan('channels:dispatch')->assertSuccessful();
        Queue::assertNotPushed(PullChannelReturns::class);
    }
}
