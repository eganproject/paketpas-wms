<?php

namespace App\Services;

use App\Models\DamagedDisposal;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductionOrder;
use App\Models\ReturnReceipt;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\SupplierReplacement;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya tempat stok barang berubah.
 *
 * Setiap perubahan selalu meninggalkan jejak di stock_movements sehingga
 * kartu stok bisa direkonstruksi dan saldo bisa ditelusuri.
 */
class StockService
{
    /**
     * Posting barang masuk: stok bertambah.
     */
    public function postInbound(Inbound $inbound): void
    {
        if ($inbound->isPosted()) {
            throw ValidationException::withMessages([
                'status' => 'Dokumen ini sudah diposting sebelumnya.',
            ]);
        }

        $inbound->loadMissing('items');

        if ($inbound->items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Dokumen belum memiliki baris barang.',
            ]);
        }

        DB::transaction(function () use ($inbound) {
            foreach ($inbound->items as $item) {
                // Yang rusak adalah bagian dari jumlah yang diterima, bukan
                // tambahan di luarnya — jadi keduanya dipisah di sini supaya
                // saldo layak jual tidak pernah memuat barang yang penyok.
                // Lokasi rak baris ini (modul Lokasi Rak): barang layak jual
                // langsung tercatat di rak; tanpa lokasi masuk antrean putaway.
                // Batch (modul Batch & Kedaluwarsa): kode dari petugas, atau
                // nomor dokumen ini bila dikosongkan.
                $lot = [
                    'code' => $item->lot_code ?: $inbound->code,
                    'expiry' => $item->expiry_date,
                    'cost' => $item->unit_cost,
                ];

                if ($item->goodQuantity() > 0) {
                    $this->move($item->product_id, 'in', $item->goodQuantity(), $inbound, "Barang masuk {$inbound->code}",
                        locationId: $item->location_id ? (int) $item->location_id : null, lot: $lot);
                }

                if ($item->damaged_quantity > 0) {
                    $this->move(
                        $item->product_id, 'in', $item->damaged_quantity, $inbound,
                        "Barang masuk rusak {$inbound->code}", StockMovement::BUCKET_DAMAGED, lot: $lot,
                    );
                }
            }

            $inbound->forceFill([
                'status' => Inbound::STATUS_POSTED,
                'posted_at' => now(),
            ])->save();

            // Satu kode QR per koli fisik, untuk ditempel dan dilacak.
            \App\Models\Carton::createForInbound($inbound);
        });
    }

    /**
     * Posting barang keluar: stok berkurang.
     */
    public function postOutbound(Outbound $outbound): void
    {
        if ($outbound->isPosted()) {
            throw ValidationException::withMessages([
                'status' => 'Dokumen ini sudah diproses sebelumnya.',
            ]);
        }

        $outbound->loadMissing('items.product');

        if ($blockers = $outbound->postingBlockers()) {
            throw ValidationException::withMessages(['status' => $blockers]);
        }

        $this->guardAgainstNegativeStock($outbound->items, $outbound->warehouseId());

        DB::transaction(function () use ($outbound) {
            foreach ($outbound->items as $item) {
                $this->move($item->product_id, 'out', $item->quantity, $outbound, "Barang keluar {$outbound->code}");
            }

            $outbound->forceFill([
                'status' => Outbound::STATUS_POSTED,
                'posted_at' => now(),
            ])->save();
        });
    }

    /**
     * Batalkan pengiriman yang sudah diposting: stok kembali, dokumen kembali
     * ke draft (tidak lagi dihitung terkirim). Dipakai saat pembeli membatalkan
     * pesanan pada hari yang sama dengan QC kemas. Jejaknya tetap ada di kartu
     * stok (keluar lalu masuk lagi) dan di kolom reversed_at.
     */
    public function reverseOutbound(Outbound $outbound, string $description): void
    {
        if (! $outbound->isPosted()) {
            throw ValidationException::withMessages([
                'status' => 'Dokumen ini belum dikirim, jadi tidak ada stok yang perlu dikembalikan.',
            ]);
        }

        $outbound->loadMissing('items');

        DB::transaction(function () use ($outbound, $description) {
            // Dibaca ulang dengan kunci: dua permintaan batal yang bersamaan
            // tidak boleh sama-sama mengembalikan stok.
            if (Outbound::lockForUpdate()->whereKey($outbound->getKey())->value('status') !== Outbound::STATUS_POSTED) {
                throw ValidationException::withMessages([
                    'status' => 'Dokumen ini sudah dibatalkan, stoknya sudah dikembalikan.',
                ]);
            }

            foreach ($outbound->items as $item) {
                // Unit kembali ke batch yang tadi dipakai.
                $this->move($item->product_id, 'in', $item->quantity, $outbound, $description, lot: ['restore' => $outbound]);
            }

            $outbound->forceFill([
                'status' => Outbound::STATUS_DRAFT,
                'posted_at' => null,
                'submitted_at' => null,
                'submitted_by' => null,
                'approved_at' => null,
                'approved_by' => null,
                'reversed_at' => now(),
                'reversed_by' => auth()->id(),
            ])->save();
        });
    }

    /**
     * Terima retur: hanya barang berkondisi layak jual yang kembali ke stok.
     * Barang rusak tetap tercatat pada dokumen tetapi tidak menambah stok.
     */
    public function postReturn(ReturnReceipt $return): void
    {
        if ($return->isPosted()) {
            throw ValidationException::withMessages([
                'status' => 'Dokumen ini sudah diterima sebelumnya.',
            ]);
        }

        $return->loadMissing('items');

        if ($blockers = $return->postingBlockers()) {
            throw ValidationException::withMessages(['status' => $blockers]);
        }

        DB::transaction(function () use ($return) {
            // Batch barang retur: kode yang diisi petugas, lalu batch yang
            // dulu dipakai pengiriman resinya, lalu nomor dokumen retur.
            $shipped = $return->shipment_order_id ? $return->shipmentOrder?->outbound : null;
            $shipped = $shipped?->isPosted() ? $shipped : null;

            foreach ($return->items as $item) {
                $lot = filled($item->lot_code)
                    ? ['code' => $item->lot_code, 'expiry' => $item->expiry_date]
                    : ['restore' => $shipped, 'code' => $return->code];

                if ($item->good_quantity > 0) {
                    $this->move($item->product_id, 'in', $item->good_quantity, $return, "Penerimaan retur {$return->code}", lot: $lot);
                }

                // Barang rusak tidak menambah stok layak jual, tetapi tetap
                // ada fisiknya di gudang — jadi masuk ke saldo rusak.
                if ($item->damaged_quantity > 0) {
                    $this->move(
                        $item->product_id, 'in', $item->damaged_quantity, $return,
                        "Retur rusak {$return->code}", StockMovement::BUCKET_DAMAGED,
                        lot: $lot + ['restore_bucket' => StockMovement::BUCKET_GOOD],
                    );
                }
            }

            $return->forceFill([
                'status' => ReturnReceipt::STATUS_POSTED,
                'posted_at' => now(),
            ])->save();
        });
    }

    /**
     * Terapkan penyesuaian stok: saldo disamakan dengan hasil hitung fisik.
     *
     * Selisih dihitung terhadap saldo saat baris disusun (saat barang
     * dihitung), lalu dibukukan pada saldo saat disetujui. Barang yang
     * bergerak di antara keduanya tetap tercatat. Selisih yang dibukukan
     * disimpan pada barisnya.
     */
    public function postAdjustment(StockAdjustment $adjustment): void
    {
        if ($adjustment->isPosted()) {
            throw ValidationException::withMessages([
                'status' => 'Dokumen ini sudah disesuaikan sebelumnya.',
            ]);
        }

        $adjustment->loadMissing('items.product');

        if ($blockers = $adjustment->postingBlockers()) {
            throw ValidationException::withMessages(['status' => $blockers]);
        }

        DB::transaction(function () use ($adjustment) {
            foreach ($adjustment->items as $item) {
                $product = Product::lockForUpdate()->findOrFail($item->product_id);

                // Selisih terhadap saldo saat barisnya disusun (system_quantity),
                // bukan saldo saat disetujui: barang yang keluar-masuk di antara
                // keduanya memang terjadi dan tidak boleh ikut terhapus.
                $difference = $item->actual_quantity - $item->system_quantity;

                if ($difference === 0) {
                    $item->update(['applied_difference' => 0]);

                    continue;
                }

                $this->move(
                    $product->id,
                    $difference > 0 ? 'in' : 'out',
                    abs($difference),
                    $adjustment,
                    $adjustment->isForDamaged()
                        ? "Penyesuaian stok karantina {$adjustment->code} — {$adjustment->reason}"
                        : "Penyesuaian stok {$adjustment->code} — {$adjustment->reason}",
                    // Saldo yang dikoreksi disebut dokumennya: layak jual atau rusak.
                    $adjustment->stockBucket(),
                );

                $item->update(['applied_difference' => $difference]);
            }

            $adjustment->forceFill([
                'status' => StockAdjustment::STATUS_POSTED,
                'posted_at' => now(),
            ])->save();
        });
    }

    /**
     * Selesaikan dokumen pengeluaran barang.
     *
     * Unit keluar dari saldo asal yang disebut dokumennya. Bila tindakannya
     * hanya memindahkan barang antar saldo — diperbaiki atau ditandai rusak —
     * unit yang sama langsung masuk ke saldo tujuan dalam transaksi yang sama,
     * sehingga tidak pernah ada saat di mana barangnya seolah lenyap.
     */
    public function postDisposal(DamagedDisposal $disposal): void
    {
        if ($disposal->isPosted()) {
            throw ValidationException::withMessages([
                'status' => 'Dokumen ini sudah diproses sebelumnya.',
            ]);
        }

        $disposal->loadMissing('items.product', 'outputs.product');

        if ($blockers = $disposal->postingBlockers()) {
            throw ValidationException::withMessages(['status' => $blockers]);
        }

        DB::transaction(function () use ($disposal) {
            $source = $disposal->sourceBucket();
            $target = $disposal->targetBucket();

            $leaving = match (true) {
                $disposal->isRework() => "Bahan rakit ulang {$disposal->code}",
                $disposal->isFromDamaged() => "Barang karantina {$disposal->code} — {$disposal->actionLabel()}",
                default => "Pengeluaran barang {$disposal->code} — {$disposal->actionLabel()}",
            };

            $arriving = match ($target) {
                StockMovement::BUCKET_GOOD => "Perbaikan barang rusak {$disposal->code}",
                StockMovement::BUCKET_DAMAGED => "Masuk karantina {$disposal->code}",
                default => null,
            };

            foreach ($disposal->items as $item) {
                // Batch asal bisa dipilih (mis. batch kedaluwarsa); bila
                // pindah saldo, batch yang sama dibawa ke saldo tujuan.
                $taken = $this->move($item->product_id, 'out', $item->quantity, $disposal, $leaving, $source,
                    lot: $item->lot_id ? ['lot_id' => (int) $item->lot_id] : []);

                if ($target !== null) {
                    $this->move($item->product_id, 'in', $item->quantity, $disposal, $arriving, $target,
                        lot: ['carry' => $taken['taken'] ?? []]);
                }
            }

            // Hasil rakit ulang: barang jadi masuk stok layak jual dengan nomor
            // dokumen yang sama, jadi bahan dan hasilnya bisa ditelusuri
            // bersama di kartu stok.
            if ($disposal->isRework()) {
                foreach ($disposal->outputs as $output) {
                    $this->move($output->product_id, 'in', $output->quantity, $disposal,
                        "Hasil rakit ulang {$disposal->code}", StockMovement::BUCKET_GOOD, lot: ['code' => $disposal->code]);
                }
            }

            $disposal->forceFill([
                'status' => DamagedDisposal::STATUS_POSTED,
                'posted_at' => now(),
                // Retur ke pemasok belum berakhir saat stoknya keluar: barangnya
                // masih harus dikirim dan ditunggu penggantinya.
                'return_status' => $disposal->isSupplierReturn() ? DamagedDisposal::RETURN_UNSENT : null,
            ])->save();
        });
    }

    /**
     * Terima barang pengganti dari pemasok atas dokumen retur.
     *
     * Barang pengganti selalu layak jual, jadi masuk ke saldo layak jual dan
     * tercatat di kartu stok dengan nomor dokumen retur yang sama. Jumlahnya
     * tidak boleh melebihi unit yang masih ditunggu dari pemasok.
     *
     * @param  array<int|string, int|string|null>  $quantities  id baris dokumen => jumlah
     */
    public function receiveSupplierReplacement(DamagedDisposal $disposal, string $date, ?string $note, array $quantities): SupplierReplacement
    {
        return DB::transaction(function () use ($disposal, $date, $note, $quantities) {
            $this->lockSupplierReturn($disposal);

            if (! $disposal->isReturnSent()) {
                throw ValidationException::withMessages([
                    'replacement' => 'Barang pengganti hanya bisa diterima setelah retur ditandai dikirim dan sebelum selesai.',
                ]);
            }

            $lines = collect($quantities)->map(fn ($quantity) => (int) $quantity)->filter(fn ($quantity) => $quantity > 0);

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['replacement' => 'Isi jumlah barang pengganti pada minimal satu barang.']);
            }

            $items = $disposal->items->keyBy('id');

            foreach ($lines as $itemId => $quantity) {
                $item = $items->get((int) $itemId);

                if (! $item) {
                    throw ValidationException::withMessages(['replacement' => 'Barang tidak ada pada dokumen ini.']);
                }

                if ($quantity > $item->outstandingQuantity()) {
                    throw ValidationException::withMessages([
                        'replacement' => "Pengganti {$item->product->name} melebihi sisa yang ditunggu ({$item->outstandingQuantity()} {$item->product->unit}).",
                    ]);
                }
            }

            $replacement = $disposal->replacements()->create([
                'date' => $date,
                'note' => $note,
                'user_id' => auth()->id(),
            ]);

            foreach ($lines as $itemId => $quantity) {
                $item = $items->get((int) $itemId);

                $replacement->items()->create([
                    'damaged_disposal_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'quantity' => $quantity,
                ]);

                $item->increment('replaced_quantity', $quantity);

                $this->move($item->product_id, 'in', $quantity, $disposal,
                    "Pengganti dari pemasok {$disposal->code}", StockMovement::BUCKET_GOOD,
                    lot: ['code' => "{$disposal->code}-G{$replacement->id}"]);
            }

            $this->finishSupplierReturnIfSettled($disposal);

            return $replacement;
        });
    }

    /**
     * Tutup sisa retur yang tidak diganti pemasok sebagai ditolak.
     *
     * Bila barangnya dikirim balik oleh pemasok, unitnya masuk lagi ke saldo
     * asalnya; bila tidak, barangnya memang sudah tidak ada di gudang.
     */
    public function rejectSupplierReturn(DamagedDisposal $disposal, string $note, bool $backToWarehouse): void
    {
        DB::transaction(function () use ($disposal, $note, $backToWarehouse) {
            $this->lockSupplierReturn($disposal);

            if (! $disposal->isReturnSent()) {
                throw ValidationException::withMessages([
                    'reject' => 'Hanya retur yang sudah dikirim dan belum selesai yang bisa ditutup sebagai ditolak.',
                ]);
            }

            if ($disposal->outstandingQuantity() === 0) {
                throw ValidationException::withMessages(['reject' => 'Tidak ada sisa unit yang menunggu pemasok.']);
            }

            foreach ($disposal->items as $item) {
                $remaining = $item->outstandingQuantity();

                if ($remaining === 0) {
                    continue;
                }

                $item->increment('rejected_quantity', $remaining);

                if ($backToWarehouse) {
                    $this->move($item->product_id, 'in', $remaining, $disposal,
                        "Ditolak pemasok, kembali ke gudang {$disposal->code}", $disposal->sourceBucket(),
                        lot: ['restore' => $disposal, 'restore_bucket' => $disposal->sourceBucket()]);
                }
            }

            $disposal->forceFill(['close_note' => $note])->save();

            $this->finishSupplierReturnIfSettled($disposal);
        });
    }

    /**
     * Batalkan retur yang sudah diproses tetapi belum dikirim ke pemasok.
     * Unitnya kembali ke saldo asal, dan returnya tidak lagi ditunggu.
     */
    public function cancelSupplierReturn(DamagedDisposal $disposal, ?string $note): void
    {
        DB::transaction(function () use ($disposal, $note) {
            $this->lockSupplierReturn($disposal);

            if (! $disposal->isReturnUnsent()) {
                throw ValidationException::withMessages([
                    'cancel' => 'Hanya retur yang belum dikirim yang bisa dibatalkan.',
                ]);
            }

            foreach ($disposal->items as $item) {
                $remaining = $item->outstandingQuantity();

                if ($remaining === 0) {
                    continue;
                }

                $item->increment('cancelled_quantity', $remaining);

                $this->move($item->product_id, 'in', $remaining, $disposal,
                    "Batal kirim ke pemasok {$disposal->code}", $disposal->sourceBucket(),
                    lot: ['restore' => $disposal, 'restore_bucket' => $disposal->sourceBucket()]);
            }

            $disposal->forceFill([
                'return_status' => DamagedDisposal::RETURN_CANCELLED,
                'closed_at' => now(),
                'closed_by' => auth()->id(),
                'close_note' => $note,
            ])->save();
        });
    }

    protected function lockSupplierReturn(DamagedDisposal $disposal): void
    {
        $fresh = DamagedDisposal::lockForUpdate()->findOrFail($disposal->getKey());
        $disposal->setRawAttributes($fresh->getAttributes(), true);
        $disposal->load('items.product');
    }

    protected function finishSupplierReturnIfSettled(DamagedDisposal $disposal): void
    {
        $disposal->load('items');

        if ($disposal->outstandingQuantity() === 0) {
            $disposal->forceFill([
                'return_status' => DamagedDisposal::RETURN_DONE,
                'closed_at' => now(),
                'closed_by' => auth()->id(),
            ])->save();
        }
    }

    /**
     * Terapkan hasil stok opname.
     *
     * Hanya baris yang benar-benar dihitung yang dibukukan; baris yang belum
     * disentuh petugas dibiarkan apa adanya, karena tidak dihitung bukan
     * berarti nol. Selisihnya dihitung terhadap saldo pada saat rak
     * dihitung (disimpan pada baris setiap kali dihitung), jadi
     * paket yang terkirim sambil menunggu persetujuan tidak ikut terhapus.
     */
    public function postOpname(StockOpname $opname): void
    {
        if ($opname->isPosted()) {
            throw ValidationException::withMessages([
                'status' => 'Sesi opname ini sudah diterapkan sebelumnya.',
            ]);
        }

        $opname->loadMissing('items.product');

        if ($blockers = $opname->postingBlockers()) {
            throw ValidationException::withMessages(['status' => $blockers]);
        }

        DB::transaction(function () use ($opname) {
            foreach ($opname->items as $item) {
                if (! $item->isCounted()) {
                    continue;
                }

                $product = Product::lockForUpdate()->findOrFail($item->product_id);

                // Selisih terhadap saldo pada saat rak dihitung, bukan saat
                // disetujui. Paket yang terkirim (atau barang yang masuk)
                // sesudah hitungan tetap tercatat; tanpa ini stoknya kembali
                // ke angka hitungan seolah paket itu tidak pernah keluar.
                // system_quantity diperbarui setiap kali baris dihitung.
                $difference = $item->counted_quantity - $item->system_quantity;

                // Opname per lokasi rak: selisihnya dibukukan di rak itu.
                $locationId = $opname->location_id ? (int) $opname->location_id : null;

                if ($difference !== 0) {
                    $this->move(
                        $product->id,
                        $difference > 0 ? 'in' : 'out',
                        abs($difference),
                        $opname,
                        "Stok opname {$opname->code} — {$opname->scopeLabel()}",
                        locationId: $locationId,
                        strictLocation: false,
                    );
                }

                /*
                    Unit rusak yang ditemukan saat menghitung ditambahkan ke
                    saldo rusak, bukan menggantikannya: barang rusak lain bisa
                    saja tersimpan di rak yang tidak ikut dihitung sesi ini.

                    Tanpa ini, temuan seperti itu hanya membuat hasil hitung
                    lebih kecil — sehingga tercatat sebagai barang hilang,
                    padahal barangnya masih ada dan mungkin bisa diklaim.
                */
                if ($item->damaged_quantity > 0) {
                    $this->move(
                        $product->id, 'in', $item->damaged_quantity, $opname,
                        "Rusak ditemukan saat opname {$opname->code}",
                        StockMovement::BUCKET_DAMAGED,
                        locationId: $locationId,
                    );
                }

                $item->update([
                    'applied_difference' => $difference,
                    'applied_damaged' => $item->damaged_quantity,
                ]);
            }

            $opname->forceFill([
                'status' => StockOpname::STATUS_POSTED,
                'posted_at' => now(),
            ])->save();
        });
    }

    /**
     * Setel stok ke angka tertentu, mis. saat import stok awal dari Excel.
     *
     * Selisihnya tetap dicatat sebagai pergerakan stok supaya kartu stok
     * bisa direkonsiliasi seperti transaksi lain.
     *
     * @return bool Apakah stok benar-benar berubah.
     */
    public function setStock(Product $product, int $target, ProductImport $reference, string $description): bool
    {
        if ($target < 0) {
            throw ValidationException::withMessages([
                'stock' => "Stok {$product->sku} tidak boleh bernilai negatif.",
            ]);
        }

        return DB::transaction(function () use ($product, $target, $reference, $description) {
            // Angka di berkas adalah saldo gudang dokumen import ini (gudang
            // default bila tidak dipilih), bukan total semua gudang.
            $locked = Product::lockForUpdate()->findOrFail($product->id);
            $warehouseId = $reference->warehouseId();
            $current = WarehouseStock::goodIn($warehouseId, [$locked->id])[$locked->id] ?? 0;

            $difference = $target - $current;

            if ($difference === 0) {
                return false;
            }

            $this->move(
                $locked->id,
                $difference > 0 ? 'in' : 'out',
                abs($difference),
                $reference,
                $description,
            );

            return true;
        });
    }

    /**
     * Proses pindah stok: unit keluar dari gudang asal dan masuk ke gudang
     * tujuan dalam satu transaksi. Total stok barang tidak berubah.
     */
    public function postTransfer(StockTransfer $transfer): void
    {
        DB::transaction(function () use ($transfer) {
            // Dibaca ulang dengan kunci: dua klik Proses tidak boleh sama-sama
            // memindahkan stok.
            $fresh = StockTransfer::lockForUpdate()->findOrFail($transfer->getKey());

            if (! $fresh->isDraft()) {
                throw ValidationException::withMessages([
                    'status' => 'Pindah stok ini sudah diproses sebelumnya.',
                ]);
            }

            $transfer->setRawAttributes($fresh->getAttributes(), true);
            $transfer->load('items.product', 'fromWarehouse', 'toWarehouse');

            if ($transfer->items->isEmpty()) {
                throw ValidationException::withMessages(['items' => 'Belum ada barang yang dipindah.']);
            }

            if ((int) $transfer->from_warehouse_id === (int) $transfer->to_warehouse_id) {
                throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang asal dan tujuan harus berbeda.']);
            }

            if (! $transfer->toWarehouse?->is_active) {
                throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang tujuan tidak aktif.']);
            }

            $this->guardAgainstNegativeStock($transfer->items, (int) $transfer->from_warehouse_id);

            $from = $transfer->fromWarehouse->name;
            $to = $transfer->toWarehouse->name;

            foreach ($transfer->items as $item) {
                // Batch yang keluar dari gudang asal (menurut metode
                // FIFO/LIFO/FEFO) tiba di gudang tujuan dengan kode,
                // tanggal masuk, dan kedaluwarsa yang sama.
                $taken = $this->move($item->product_id, 'out', $item->quantity, $transfer,
                    "Pindah stok {$transfer->code} ke {$to}", StockMovement::BUCKET_GOOD, (int) $transfer->from_warehouse_id);
                $this->move($item->product_id, 'in', $item->quantity, $transfer,
                    "Pindah stok {$transfer->code} dari {$from}", StockMovement::BUCKET_GOOD, (int) $transfer->to_warehouse_id,
                    lot: ['carry' => $taken['taken'] ?? []]);
            }

            $this->moveTransferCartons($transfer);

            $transfer->forceFill([
                'status' => StockTransfer::STATUS_POSTED,
                'posted_at' => now(),
                'posted_by' => auth()->id(),
            ])->save();
        });
    }

    /**
     * Koli yang discan pada pindah stok ikut berpindah gudang dan riwayatnya
     * dicatat. Dicek ulang saat diproses: koli bisa saja dibuka atau dipindah
     * dokumen lain sejak draf disimpan.
     */
    protected function moveTransferCartons(StockTransfer $transfer): void
    {
        $ids = $transfer->cartonLinks()->pluck('carton_id');

        if ($ids->isEmpty()) {
            return;
        }

        $cartons = \App\Models\Carton::query()->whereIn('id', $ids->all())->lockForUpdate()->get();
        $errors = [];

        foreach ($cartons as $carton) {
            if (! $carton->isSealed()) {
                $errors[] = "Koli {$carton->code} sudah dibuka. Hapus dari daftar koli lalu proses lagi.";
            } elseif ((int) $carton->warehouse_id !== (int) $transfer->from_warehouse_id) {
                $errors[] = "Koli {$carton->code} sudah tidak berada di gudang asal.";
            }
        }

        if ($errors) {
            throw ValidationException::withMessages(['cartons' => $errors]);
        }

        foreach ($cartons as $carton) {
            $carton->update(['warehouse_id' => $transfer->to_warehouse_id]);
            $carton->record(
                \App\Models\Carton::EVENT_TRANSFERRED,
                $transfer,
                "{$transfer->code}: {$transfer->fromWarehouse->name} → {$transfer->toWarehouse->name}",
                ['from_warehouse_id' => (int) $transfer->from_warehouse_id, 'to_warehouse_id' => (int) $transfer->to_warehouse_id],
            );
        }
    }

    /**
     * Hasil produksi masuk stok: hasil bagus ke saldo layak jual, hasil cacat
     * ke saldo rusak. Dipanggil App\Production\Production di dalam
     * transaksinya.
     *
     * @param  iterable<\App\Models\ProductionOrderOutput>  $outputs
     */
    public function postProductionOutput(ProductionOrder $order, iterable $outputs): void
    {
        DB::transaction(function () use ($order, $outputs) {
            foreach ($outputs as $output) {
                // Satu batch per perintah produksi, dengan HPP produksinya.
                $lot = ['code' => $order->code, 'cost' => $output->good_quantity > 0 ? $output->unit_cost : null];

                if ($output->good_quantity > 0) {
                    $this->move($output->product_id, 'in', $output->good_quantity, $order, "Hasil produksi {$order->code}", lot: $lot);
                }

                if ($output->reject_quantity > 0) {
                    $this->move(
                        $output->product_id, 'in', $output->reject_quantity, $order,
                        "Hasil produksi cacat {$order->code}", StockMovement::BUCKET_DAMAGED, lot: $lot,
                    );
                }
            }
        });
    }

    /**
     * Catat satu pergerakan stok dan perbarui saldo barang.
     *
     * Tiap barang punya dua saldo: layak jual dan rusak, dan keduanya
     * dicatat per gudang (warehouse_stocks). Total di products selalu sama
     * dengan jumlah semua gudang. Saldo mana yang disentuh ditentukan
     * $bucket dan $warehouseId (bawaan: gudang dokumennya), dan
     * pergerakannya menyimpan keduanya supaya kartu stok bisa
     * direkonstruksi per saldo dan per gudang.
     */
    protected function move(
        int $productId,
        string $type,
        int $quantity,
        Inbound|Outbound|ReturnReceipt|ProductImport|StockAdjustment|StockOpname|DamagedDisposal|StockTransfer|ProductionOrder $reference,
        string $description,
        string $bucket = StockMovement::BUCKET_GOOD,
        ?int $warehouseId = null,
        ?int $locationId = null,
        bool $strictLocation = true,
        array $lot = [],
    ): ?array {
        // Kunci baris agar dua dokumen tidak menghitung saldo dari angka yang sama.
        $product = Product::lockForUpdate()->findOrFail($productId);

        /*
            Paket bundling tidak punya saldo, jadi tidak ada yang bisa
            digerakkan atas namanya.

            Penjagaannya ditaruh di sini, bukan di tiap pemanggil, karena
            inilah satu-satunya pintu menuju perubahan stok. Selama ia
            tertutup, tidak ada dokumen jenis apa pun — sekarang maupun yang
            ditambahkan nanti — yang bisa menghitung satu barang dua kali:
            sekali sebagai paket, sekali sebagai isinya.

            Pemeriksaannya membaca kolom pada model yang sudah dimuat baris di
            atas, jadi tidak ada kueri tambahan pada tiap pergerakan stok.
        */
        if ($product->isBundle()) {
            throw ValidationException::withMessages([
                'items' => "{$product->sku} adalah paket bundling dan tidak punya stok sendiri. Yang bergerak adalah barang isinya.",
            ]);
        }

        $warehouseId ??= $reference instanceof StockTransfer
            ? (int) $reference->from_warehouse_id
            : $reference->warehouseId();
        $warehouse = Warehouse::query()->findOrFail($warehouseId);

        $column = $bucket === StockMovement::BUCKET_DAMAGED ? 'damaged_stock' : 'stock';
        $rows = $this->lockedWarehouseRows($product);
        $row = $rows->get($warehouseId) ?? new WarehouseStock([
            'warehouse_id' => $warehouseId,
            'product_id' => $product->id,
            'stock' => 0,
            'damaged_stock' => 0,
        ]);

        $current = (int) $product->{$column};
        $balance = $type === 'in' ? $current + $quantity : $current - $quantity;
        $warehouseCurrent = (int) $row->{$column};
        $warehouseBalance = $type === 'in' ? $warehouseCurrent + $quantity : $warehouseCurrent - $quantity;

        if ($balance < 0 || $warehouseBalance < 0) {
            $where = Warehouse::isMulti() ? " di {$warehouse->name}" : '';
            $left = min($warehouseCurrent, $current);

            throw ValidationException::withMessages([
                'items' => $bucket === StockMovement::BUCKET_DAMAGED
                    ? "Stok karantina {$product->name}{$where} tidak mencukupi (tersisa {$left} {$product->unit})."
                    : "Stok {$product->name}{$where} tidak mencukupi (tersisa {$left} {$product->unit}).",
            ]);
        }

        $row->forceFill([$column => $warehouseBalance])->save();
        $product->forceFill([$column => $balance])->save();

        // Rincian per lokasi rak (modul Lokasi Rak); tidak melakukan apa-apa
        // bila modulnya mati atau barang ini belum pernah ditempatkan.
        app(\App\Locations\LocationLedger::class)->afterMove(
            $product, $warehouseId, $bucket, $type, $quantity, $warehouseBalance,
            $locationId, $reference, $description, $strictLocation,
        );

        // Rincian per batch (modul Batch & Kedaluwarsa): batch mana yang
        // masuk/keluar menurut metode FIFO/LIFO/FEFO klien.
        $lots = app(\App\Lots\LotLedger::class);
        $outcome = $lots->afterMove(
            $product, $warehouseId, $bucket, $type, $quantity, $warehouseBalance,
            $reference, $description, $lot,
        );

        // HPP mutasi: rata-rata bergerak, atau harga pokok batch yang benar-
        // benar bergerak bila metode HPP klien "ikuti batch" (FIFO/FEFO).
        $lotCosting = $outcome !== null && $lots->lotCosting();
        $unitCost = $lotCosting && $outcome['unit_cost'] !== null ? $outcome['unit_cost'] : $product->cost;

        StockMovement::create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'type' => $type,
            'bucket' => $bucket,
            'quantity' => $quantity,
            'balance_after' => $balance,
            'warehouse_balance_after' => $warehouseBalance,
            // HPP saat mutasi, dasar nilai jurnal persediaan (modul Akuntansi).
            'unit_cost' => $unitCost,
            'reference_type' => $reference->getMorphClass(),
            'reference_id' => $reference->getKey(),
            'description' => $description,
            'user_id' => auth()->id(),
        ]);

        if ($lotCosting) {
            $lots->refreshProductCost($product);
        }

        return $outcome;
    }

    /**
     * Saldo per gudang satu barang, dikunci, dan sudah disamakan dengan
     * totalnya. Selisih dari saldo yang ditulis langsung ke products (data
     * lama, impor di luar aplikasi) dibukukan ke gudang default, sama
     * seperti yang ditampilkan WarehouseStock::breakdown.
     *
     * Dipanggil sesudah baris products dikunci, jadi dua mutasi barang yang
     * sama tidak bisa menyusun baris ini bersamaan.
     *
     * @return \Illuminate\Support\Collection<int, WarehouseStock> warehouse_id => baris
     */
    protected function lockedWarehouseRows(Product $product): \Illuminate\Support\Collection
    {
        $rows = WarehouseStock::query()->lockForUpdate()->where('product_id', $product->id)->get()->keyBy('warehouse_id');

        $driftGood = (int) $product->stock - (int) $rows->sum('stock');
        $driftDamaged = (int) $product->damaged_stock - (int) $rows->sum('damaged_stock');

        if ($driftGood !== 0 || $driftDamaged !== 0) {
            $defaultId = Warehouse::defaultId();
            $default = $rows->get($defaultId) ?? new WarehouseStock([
                'warehouse_id' => $defaultId,
                'product_id' => $product->id,
                'stock' => 0,
                'damaged_stock' => 0,
            ]);
            $default->forceFill([
                'stock' => (int) $default->stock + $driftGood,
                'damaged_stock' => (int) $default->damaged_stock + $driftDamaged,
            ])->save();
            $rows->put($defaultId, $default);
        }

        return $rows;
    }

    /**
     * Cek ketersediaan stok di gudang sumber sebelum transaksi dimulai
     * supaya pesan error bisa menyebut semua barang yang bermasalah sekaligus.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\OutboundItem|\App\Models\StockTransferItem>  $items
     */
    protected function guardAgainstNegativeStock($items, int $warehouseId): void
    {
        $errors = [];
        $groups = $items->groupBy('product_id');
        $available = WarehouseStock::goodIn($warehouseId, $groups->keys());
        $where = Warehouse::isMulti() ? ' di '.Warehouse::query()->whereKey($warehouseId)->value('name') : '';

        foreach ($groups as $productId => $group) {
            $product = $group->first()->product ?? Product::find($productId);
            $needed = $group->sum('quantity');
            $have = $available[$productId] ?? 0;

            if ($product && $needed > $have) {
                $errors[] = "Stok {$product->name}{$where} tidak mencukupi: butuh {$needed}, tersedia {$have} {$product->unit}.";
            }
        }

        if ($errors) {
            throw ValidationException::withMessages(['items' => $errors]);
        }
    }
}
