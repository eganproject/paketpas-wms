<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;

/**
 * Dokumen modul Bahan Baku, Pembelian, atau Produksi baru saja berlaku
 * (atau dibatalkan). Modul Akuntansi mendengarkan ini untuk membuat ulang
 * jurnal dokumen tersebut; tanpa modul Akuntansi, tidak ada yang terjadi.
 */
class InventoryDocumentPosted
{
    public function __construct(public readonly Model $document) {}
}
