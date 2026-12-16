<?php

namespace Tests\Feature\Admin;

use App\Models\DamagedDisposal;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ReturnReceipt;
use App\Models\ShipmentOrder;
use App\Models\StockAdjustment;
use App\Models\StockOpname;
use App\Models\User;
use App\Support\DateRange;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Saringan rentang tanggal pada seluruh daftar dokumen.
 *
 * Yang gampang salah bukan penulisan query-nya melainkan penanganan tepinya:
 * batasnya harus inklusif di kedua ujung, sisi yang kosong tidak boleh ikut
 * membatasi, dan masukan yang tidak terbaca harus diabaikan alih-alih
 * menjatuhkan halaman.
 */
class DateFilterTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->product = Product::create([
            'sku' => 'FLT-OLI-STD', 'name' => 'Filter Oli Standar', 'unit' => 'pcs', 'min_stock' => 0,
        ]);
    }

    /* --------------------------------------------------- tiap halaman ---- */

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pages(): array
    {
        return [
            'barang masuk' => ['inbound', 'admin.inbounds.index'],
            'barang keluar' => ['outbound', 'admin.outbounds.index'],
            'penerimaan retur' => ['return', 'admin.returns.index'],
            'penyesuaian stok' => ['adjustment', 'admin.adjustments.index'],
            'stok opname' => ['opname', 'admin.opnames.index'],
            'barang rusak' => ['disposal', 'admin.disposals.index'],
            'status resi' => ['order', 'admin.orders.index'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_a_list_can_be_narrowed_to_a_date_range(string $kind, string $route): void
    {
        $old = $this->makeDocument($kind, Carbon::parse('2026-07-01'), 'LAMA');
        $recent = $this->makeDocument($kind, Carbon::parse('2026-08-05'), 'BARU');

        $this->actingAs($this->admin)
            ->get($this->page($route, ['from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk()
            ->assertSee($recent)
            ->assertDontSee($old);

        // Rentang penuh harus diminta terang-terangan.
        $this->actingAs($this->admin)->get($this->page($route, ['range' => DateRange::ALL]))
            ->assertOk()
            ->assertSee($recent)
            ->assertSee($old);
    }

    /**
     * Daftar terbuka pada hari berjalan.
     *
     * Pekerjaan gudang hampir selalu tentang hari ini, dan daftar yang membuka
     * seluruh riwayat memaksa orang menyaring ulang setiap kali.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_a_list_opens_on_the_current_day(string $kind, string $route): void
    {
        $today = $this->makeDocument($kind, Carbon::today(), 'HARIINI');
        $old = $this->makeDocument($kind, Carbon::today()->subMonth(), 'LAMA');

        $this->actingAs($this->admin)->get($this->page($route))
            ->assertOk()
            ->assertSee($today)
            ->assertDontSee($old);
    }

    /**
     * Mengosongkan tanggal tidak lagi berarti "semua": kosong berarti hari ini.
     * Tanpa penanda tersendiri, daftar tidak akan pernah bisa dibuka penuh.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_the_full_range_needs_its_own_marker(string $kind, string $route): void
    {
        $old = $this->makeDocument($kind, Carbon::today()->subMonth(), 'LAMA');

        $this->actingAs($this->admin)->get($this->page($route, ['from' => '', 'to' => '']))
            ->assertOk()
            ->assertDontSee($old);

        $this->actingAs($this->admin)->get($this->page($route, ['range' => DateRange::ALL]))
            ->assertOk()
            ->assertSee($old);
    }

    /**
     * Rentangnya inklusif di kedua ujung. Orang yang menulis 1–31 Agustus
     * bermaksud memasukkan tanggal 1 dan 31 itu sendiri.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_both_ends_of_the_range_are_included(string $kind, string $route): void
    {
        $first = $this->makeDocument($kind, Carbon::parse('2026-08-01'), 'AWAL');
        $last = $this->makeDocument($kind, Carbon::parse('2026-08-31'), 'AKHIR');

        $this->actingAs($this->admin)
            ->get($this->page($route, ['from' => '2026-08-01', 'to' => '2026-08-31']))
            ->assertOk()
            ->assertSee($first)
            ->assertSee($last);
    }

    /** Satu sisi saja berarti tak berbatas di sisi lainnya. */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_one_sided_ranges_only_bind_on_that_side(string $kind, string $route): void
    {
        $old = $this->makeDocument($kind, Carbon::parse('2026-07-01'), 'LAMA');
        $recent = $this->makeDocument($kind, Carbon::parse('2026-08-05'), 'BARU');

        $this->actingAs($this->admin)->get($this->page($route, ['from' => '2026-08-01']))
            ->assertOk()->assertSee($recent)->assertDontSee($old);

        $this->actingAs($this->admin)->get($this->page($route, ['to' => '2026-07-31']))
            ->assertOk()->assertSee($old)->assertDontSee($recent);
    }

    /**
     * Alamat yang disalin tempel sering rusak sebagian. Daftar yang tetap
     * tampil apa adanya lebih berguna daripada halaman galat.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_an_unreadable_date_is_ignored_instead_of_breaking_the_page(string $kind, string $route): void
    {
        $today = $this->makeDocument($kind, Carbon::today(), 'HARIINI');

        // Diabaikan berarti jatuh ke bawaannya, bukan menjatuhkan halaman.
        $this->actingAs($this->admin)
            ->get($this->page($route, ['from' => 'kemarin', 'to' => '31-08-2026']))
            ->assertOk()
            ->assertSee($today);
    }

    /* --------------------------------------------------- kasus khusus ---- */

    /**
     * Resi disaring menurut hari berkasnya diunggah, bukan hari pesanannya
     * dibuat di marketplace.
     *
     * Keduanya sering berbeda hari — berkas Ginee lazim diunduh dan diunggah
     * sehari setelah pesanannya masuk. Bagi gudang "hari ini" berarti batch
     * yang barusan diunggah, dan menyaring menurut tanggal pesanan justru
     * menyembunyikan persis pekerjaan yang sedang menunggu.
     */
    public function test_waybills_are_filtered_by_the_upload_date_not_the_order_date(): void
    {
        $order = $this->makeOrder(
            uploadedAt: Carbon::parse('2026-08-05 13:00'),
            tracking: 'SPXID111',
            orderedAt: Carbon::parse('2026-08-04 09:30'),
        );

        $this->assertSame(1, ShipmentOrder::dateBetween(new DateRange('2026-08-05', '2026-08-05'))->count());
        $this->assertSame(0, ShipmentOrder::dateBetween(new DateRange('2026-08-04', '2026-08-04'))->count());

        $this->actingAs($this->admin)
            ->get(route('admin.orders.index', ['from' => '2026-08-05', 'to' => '2026-08-05']))
            ->assertOk()
            ->assertSee($order->tracking_number);

        // Hari pesanannya tidak lagi menemukan apa pun.
        $this->actingAs($this->admin)
            ->get(route('admin.orders.index', ['from' => '2026-08-04', 'to' => '2026-08-04']))
            ->assertOk()
            ->assertDontSee($order->tracking_number);
    }



    /**
     * Resi diurutkan menurut tanggal yang sama dengan yang dipakai saringannya.
     *
     * Sebelumnya urutannya menurut nomor baris, yang berarti urutan masuknya
     * berkas import — bukan urutan pesanannya. Menyaring menurut satu tanggal
     * lalu mengurutkan menurut hal lain membuat halaman pertama tidak berisi
     * yang paling baru.
     */
    public function test_waybills_are_ordered_by_the_date_the_filter_uses(): void
    {
        // Sengaja dimasukkan terbalik: yang tertua justru punya id terbesar.
        $this->makeOrder(Carbon::parse('2026-08-01'), 'SPX-TENGAH');
        $this->makeOrder(Carbon::parse('2026-08-06'), 'SPX-BARU');
        $this->makeOrder(Carbon::parse('2026-07-20'), 'SPX-LAMA');

        foreach (['admin.orders.index'] as $route) {
            $html = $this->actingAs($this->admin)
                ->get($this->page($route, ['range' => DateRange::ALL]))
                ->assertOk()
                ->getContent();

            $order = collect(['SPX-BARU', 'SPX-TENGAH', 'SPX-LAMA'])
                ->sortBy(fn (string $needle) => strpos($html, $needle))
                ->values()
                ->all();

            $this->assertSame(['SPX-BARU', 'SPX-TENGAH', 'SPX-LAMA'], $order, "Urutan salah pada {$route}.");
        }
    }

    /* --------------------------------------------------- helpers --------- */

    /**
     * @return string Penanda yang pasti tampil di halamannya.
     */
    protected function makeDocument(string $kind, Carbon $date, string $marker): string
    {
        return match ($kind) {
            'inbound' => tap(Inbound::create([
                'code' => 'IN-'.$marker, 'date' => $date, 'status' => Inbound::STATUS_DRAFT,
            ]), fn ($doc) => $doc->items()->create(['product_id' => $this->product->id, 'quantity' => 1]))->code,

            'outbound' => tap(Outbound::create([
                'code' => 'OUT-'.$marker, 'date' => $date, 'type' => Outbound::TYPE_REGULAR,
                'recipient' => 'Bengkel', 'status' => Outbound::STATUS_DRAFT,
            ]), fn ($doc) => $doc->items()->create(['product_id' => $this->product->id, 'quantity' => 1]))->code,

            'return' => tap(ReturnReceipt::create([
                'code' => 'RET-'.$marker, 'date' => $date, 'type' => ReturnReceipt::TYPE_REGULAR,
                'sender' => 'Pembeli', 'status' => ReturnReceipt::STATUS_DRAFT,
            ]), fn ($doc) => $doc->items()->create([
                'product_id' => $this->product->id, 'quantity' => 1, 'good_quantity' => 1, 'damaged_quantity' => 0,
            ]))->code,

            'adjustment' => tap(StockAdjustment::create([
                'code' => 'ADJ-'.$marker, 'date' => $date, 'reason' => 'rusak',
                'status' => StockAdjustment::STATUS_DRAFT,
            ]), fn ($doc) => $doc->items()->create([
                'product_id' => $this->product->id, 'actual_quantity' => 1,
            ]))->code,

            'opname' => StockOpname::create([
                'code' => 'OPN-'.$marker, 'date' => $date, 'scope' => 'all',
                'status' => StockOpname::STATUS_DRAFT,
            ])->code,

            'disposal' => tap(DamagedDisposal::create([
                'code' => 'DSP-'.$marker, 'date' => $date, 'action' => 'dibuang',
                'status' => DamagedDisposal::STATUS_DRAFT,
            ]), fn ($doc) => $doc->items()->create([
                'product_id' => $this->product->id, 'quantity' => 1,
            ]))->code,

            'order' => $this->makeOrder($date, 'SPX'.$marker)->tracking_number,
        };
    }

    /**
     * Yang menentukan saringan adalah kapan resinya masuk ke sistem, jadi
     * waktunya digeser saat barisnya dibuat — bukan sekadar diisikan ke kolom
     * tanggal pesanan.
     */
    protected function makeOrder(?Carbon $uploadedAt, string $tracking, ?Carbon $orderedAt = null): ShipmentOrder
    {
        if ($uploadedAt) {
            $this->travelTo($uploadedAt);
        }


        $order = \App\Models\ShipmentOrder::create([
            'tracking_number' => $tracking,
            'order_number' => 'INV-'.$tracking,
            'marketplace' => 'Shopee',
            'courier' => 'SPX',
            'order_date' => $orderedAt ?? $uploadedAt,
        ]);

        $order->items()->create([
            'sku' => $this->product->sku,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'quantity' => 1,
        ]);

        if ($uploadedAt) {
            $this->travelBack();
        }

        return $order;
    }

    /**
     * Alamat daftar yang diuji. Riwayat pengeluaran barang rusak berada di
     * tab tersendiri, bukan tab bawaan halamannya.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function page(string $route, array $parameters = []): string
    {
        if ($route === 'admin.disposals.index') {
            $parameters = ['tab' => 'riwayat'] + $parameters;
        }

        return route($route, $parameters);
    }
}
