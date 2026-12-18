<?php

namespace Tests\Feature\Claims;

use App\Channels\ChannelOrderIngestor;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\ChannelReturn;
use App\Models\JournalEntry;
use App\Models\MarketplaceClaim;
use App\Models\MarketplaceClaimAttachment;
use App\Models\Product;
use App\Models\ReturnReceipt;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Klaim retur & barang hilang: deteksi, alur status, bukti, jurnal, izin. */
class MarketplaceClaimTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private User $admin;

    private ChannelAccount $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->shop = $this->account('SHOP-A', ['name' => 'Toko Alfa']);
        $this->product('KAOS', 50);
    }

    private function order(string $id, string $status, int $daysAgo): ChannelOrder
    {
        $order = app(ChannelOrderIngestor::class)->ingest($this->shop, new ChannelOrderData(
            externalOrderId: $id, status: $status,
            items: [new ChannelOrderItemData(2, 'P-1', 'V-1', 'KAOS', 'Kaos Hitam', '50000')],
            totalAmount: '100000', orderedAt: now()->subDays($daysAgo + 1), updatedAt: now()->subDays($daysAgo),
        ));
        $order->forceFill(['external_updated_at' => now()->subDays($daysAgo), 'tracking_number' => 'RESI-'.$id, 'courier' => 'J&T'])->save();

        return $order;
    }

    private function channelReturn(string $id, string $orderId, int $daysAgo, ?int $receiptId = null): ChannelReturn
    {
        $return = new ChannelReturn([
            'channel_account_id' => $this->shop->id, 'external_return_id' => $id, 'external_order_id' => $orderId,
            'status' => 'processing', 'reason' => 'changed_mind', 'needs_goods_back' => true, 'is_final' => false,
            'tracking_number' => 'RTR-'.$id, 'refund_amount' => '100000',
            'items' => [['external_product_id' => 'P-1', 'external_variant_id' => 'V-1', 'external_sku' => 'KAOS', 'quantity' => 2]],
            'external_created_at' => now()->subDays($daysAgo), 'external_updated_at' => now()->subDays($daysAgo),
        ]);
        $return->forceFill(['link_status' => $receiptId ? ChannelReturn::LINK_LINKED : ChannelReturn::LINK_WAITING, 'return_receipt_id' => $receiptId])->save();

        return $return;
    }

    private function next(): self
    {
        return $this->actingAs($this->admin)->withHeader('X-Paketpas-Client', 'next');
    }

    public function test_candidates_are_detected_and_claim_flows_to_paid_with_journal(): void
    {
        Storage::fake('local');

        // Retur lama tanpa barang kembali (draf dokumen belum diposting) -> kandidat.
        $draft = ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(), 'date' => now()->toDateString(), 'type' => ReturnReceipt::TYPE_MARKETPLACE,
            'sender' => 'Pembeli', 'tracking_number' => 'RTR-R1', 'status' => ReturnReceipt::STATUS_DRAFT,
        ]);
        $this->order('ORD-R1', 'returned', 30);
        $old = $this->channelReturn('R1', 'ORD-R1', 20, $draft->id);
        $this->channelReturn('R2', 'ORD-R1', 3); // masih baru: belum kandidat

        // Paket tertahan di kurir.
        $stuck = $this->order('ORD-T1', 'shipped', 10);
        $this->order('ORD-T2', 'shipped', 2); // masih wajar
        $this->order('ORD-OK', 'completed', 10);

        $index = $this->next()->get(route('admin.claims.index', ['tab' => 'candidates']))->assertOk();
        $index->assertJsonPath('data.candidateCounts.return_overdue', 1)
            ->assertJsonPath('data.candidateCounts.transit_overdue', 1)
            ->assertJsonCount(2, 'data.candidates');

        // Isian awal dari retur: barang & nilai dari pesanan.
        $prefill = $this->next()->get(route('admin.claims.prefill', ['kind' => 'return_overdue', 'id' => $old->id]))->assertOk();
        $prefill->assertJsonPath('data.draft.type', MarketplaceClaim::TYPE_RETURN_NOT_RECEIVED)
            ->assertJsonPath('data.draft.channel_return_id', $old->id)
            ->assertJsonPath('data.items.0.quantity', 2);
        $this->assertEquals(50000, $prefill->json('data.items.0.unit_value'));

        $attributes = $prefill->json('data.draft');
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.claims.store'), $attributes + [
            'items' => $prefill->json('data.items'),
            'files' => [UploadedFile::fake()->image('label.jpg'), UploadedFile::fake()->create('kemas.mp4', 2048, 'video/mp4')],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $claim = MarketplaceClaim::query()->firstOrFail();
        $this->assertSame('draft', $claim->status);
        $this->assertSame('100000.00', $claim->claimed_amount);
        $this->assertSame(2, $claim->attachments()->count());
        $this->assertSame(['photo', 'video'], $claim->attachments()->orderBy('id')->pluck('kind')->all());
        $this->assertSame($draft->id, $claim->return_receipt_id);

        // Kejadian yang sudah diklaim tidak muncul lagi.
        $this->next()->get(route('admin.claims.index', ['tab' => 'candidates']))
            ->assertJsonPath('data.candidateCounts.return_overdue', 0);

        // Bukti bisa dibuka & ditambah.
        $file = $claim->attachments()->first();
        $this->flushHeaders();
        $this->actingAs($this->admin)->get(route('admin.claims.attachments.show', [$claim, $file]))->assertOk();
        $this->actingAs($this->admin)->post(route('admin.claims.attachments.store', $claim), [
            'files' => [UploadedFile::fake()->create('chat.pdf', 100, 'application/pdf')], 'note' => 'chat CS',
        ])->assertSessionHasNoErrors();
        $this->assertSame('document', $claim->attachments()->reorder('id', 'desc')->value('kind'));

        // Alur: ajukan -> disetujui -> dana diterima.
        $this->actingAs($this->admin)->put(route('admin.claims.status', $claim), ['status' => 'paid', 'received_amount' => 1])
            ->assertSessionHasErrors('status');
        $this->actingAs($this->admin)->put(route('admin.claims.status', $claim), ['status' => 'submitted', 'external_claim_ref' => 'TKT-9'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('admin.claims.status', $claim), ['status' => 'approved', 'approved_amount' => 90000])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('admin.claims.status', $claim), ['status' => 'paid'])
            ->assertSessionHasErrors('received_amount');
        $this->actingAs($this->admin)->put(route('admin.claims.status', $claim), ['status' => 'paid', 'received_amount' => 90000, 'received_date' => now()->toDateString()])
            ->assertSessionHasNoErrors();

        $claim->refresh();
        $this->assertSame('paid', $claim->status);
        $this->assertSame('TKT-9', $claim->external_claim_ref);
        $this->assertSame(4, $claim->events()->count());

        $entry = JournalEntry::query()->where('source_type', $claim->getMorphClass())->where('source_id', $claim->id)->firstOrFail();
        $this->assertEquals(90000, $entry->total);
        $this->assertEqualsCanonicalizing(
            ['1-1300' => [90000.0, 0.0], '4-9200' => [0.0, 90000.0]],
            $entry->lines()->with('account')->get()->mapWithKeys(fn ($l) => [$l->account->code => [(float) $l->debit, (float) $l->credit]])->all(),
        );

        // Dibuka lagi: jurnal dihapus.
        $this->actingAs($this->admin)->put(route('admin.claims.status', $claim), ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->assertNull($claim->refresh()->received_amount);
        $this->assertFalse(JournalEntry::query()->where('source_type', $claim->getMorphClass())->where('source_id', $claim->id)->exists());

        // Klaim paket hilang ke kurir, ditolak wajib beralasan.
        $prefill = $this->next()->get(route('admin.claims.prefill', ['kind' => 'transit_overdue', 'id' => $stuck->id]))
            ->assertJsonPath('data.draft.type', MarketplaceClaim::TYPE_LOST)
            ->assertJsonPath('data.draft.tracking_number', 'RESI-ORD-T1');
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.claims.store'), ['party' => 'courier'] + $prefill->json('data.draft') + ['items' => $prefill->json('data.items')])
            ->assertSessionHasNoErrors();
        $lost = MarketplaceClaim::query()->where('channel_order_id', $stuck->id)->firstOrFail();
        $this->assertSame('courier', $lost->party);
        $this->actingAs($this->admin)->put(route('admin.claims.status', $lost), ['status' => 'submitted'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('admin.claims.status', $lost), ['status' => 'rejected'])->assertSessionHasErrors('note');
        $this->actingAs($this->admin)->put(route('admin.claims.status', $lost), ['status' => 'rejected', 'note' => 'bukti kurang'])->assertSessionHasNoErrors();

        // Daftar, detail, Excel, dan tautan di Rekonsiliasi Dana.
        $this->next()->get(route('admin.claims.index'))->assertOk()
            ->assertJsonCount(2, 'data.claims.data')
            ->assertJsonPath('data.summary.open', 1);
        $this->next()->get(route('admin.claims.show', $claim))->assertOk()
            ->assertJsonPath('data.claim.code', $claim->code)
            ->assertJsonCount(3, 'data.claim.attachments')
            ->assertJsonPath('data.order.external_order_id', 'ORD-R1');
        $this->next()->get(route('admin.channels.settlements.index', ['search' => 'ORD-T1', 'from' => now()->subDays(60)->toDateString()]))->assertOk()
            ->assertJsonPath("data.claims.{$stuck->id}.0.code", $lost->code);
        $this->flushHeaders();
        $this->actingAs($this->admin)->get(route('admin.claims.export'))->assertOk();
    }

    public function test_return_received_damaged_is_a_candidate(): void
    {
        $product = Product::where('sku', 'KAOS')->firstOrFail();
        $receipt = ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(), 'date' => now()->subDays(2)->toDateString(), 'type' => ReturnReceipt::TYPE_MARKETPLACE,
            'sender' => 'Pembeli', 'tracking_number' => 'RTR-X', 'status' => ReturnReceipt::STATUS_POSTED,
        ]);
        $receipt->items()->create(['product_id' => $product->id, 'quantity' => 2, 'good_quantity' => 1, 'damaged_quantity' => 1]);

        $this->next()->get(route('admin.claims.index', ['tab' => 'candidates', 'kind' => 'return_problem']))->assertOk()
            ->assertJsonPath('data.candidateCounts.return_problem', 1)
            ->assertJsonPath('data.candidates.0.detail', '1 barang rusak');

        $this->next()->get(route('admin.claims.prefill', ['kind' => 'return_problem', 'id' => $receipt->id]))->assertOk()
            ->assertJsonPath('data.draft.type', MarketplaceClaim::TYPE_RETURN_DAMAGED)
            ->assertJsonPath('data.items.0.quantity', 1);
    }

    public function test_permissions_sensitive_values_and_module_switch(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $order = $this->order('ORD-1', 'shipped', 10);

        // Staf gudang boleh membuat klaim & unggah bukti, tanpa melihat nilai.
        $this->actingAs($staff)->post(route('admin.claims.store'), [
            'type' => 'lost_in_transit', 'party' => 'marketplace', 'channel_order_id' => $order->id,
            'external_order_id' => 'ORD-1', 'claimed_amount' => 999999999,
            'files' => [UploadedFile::fake()->image('foto.png')],
        ])->assertSessionHasNoErrors();
        $claim = MarketplaceClaim::query()->firstOrFail();
        $this->assertSame('100000.00', $claim->claimed_amount, 'nilai dari pesanan, bukan isian staf');

        $this->actingAs($staff)->withHeader('X-Paketpas-Client', 'next')->get(route('admin.claims.show', $claim))->assertOk()
            ->assertJsonMissingPath('data.claim.claimed_amount');
        $this->flushHeaders();
        $this->actingAs($staff)->put(route('admin.claims.status', $claim), ['status' => 'submitted'])->assertForbidden();

        // Tenant lain tidak bisa membuka bukti.
        $other = $this->makeTenant('lain');
        $this->as($other, function () use ($claim) {
            $user = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id')]);
            $this->actingAs($user)->get(route('admin.claims.show', $claim->id))->assertNotFound();
        });

        // Modul ditutup pemilik SaaS: halaman hilang, data tetap.
        Tenant::query()->whereKey(1)->update(['module_overrides' => ['marketplace_claims' => false]]);
        $this->actingAs($this->admin)->get(route('admin.claims.index'))->assertForbidden();
        Tenant::query()->whereKey(1)->update(['module_overrides' => null]);
        $this->assertSame(1, MarketplaceClaim::query()->count());
        $this->assertSame(1, MarketplaceClaimAttachment::query()->count());
    }
}
