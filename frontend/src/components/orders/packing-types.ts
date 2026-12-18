/** Baris ringkasan barang dari App\Support\PackingList. */
export interface PackingRow {
  product_id: number | null;
  sku: string;
  name: string | null;
  from_bundle: boolean;
  ordered: number;
  scanned: number;
  remaining: number;
  orders: number;
  open_orders?: number;
  open_resi?: string[];
  image_url: string | null;
  matched: boolean;
  stock?: number;
  /** Modul Lokasi Rak: saran rak ambil untuk sisa yang belum dikemas. */
  pick_label?: string | null;
  pick_first?: string | null;
  /** Modul Batch & Kedaluwarsa: batch yang diambil (FIFO/FEFO/LIFO). */
  lot_label?: string | null;
}

export interface PackingTotals {
  orders: number;
  orders_done: number;
  orders_open: number;
  skus: number;
  ordered: number;
  scanned: number;
  remaining: number;
  unmatched: number;
}

/** floor(scanned * 100 / ordered) seperti di Blade. */
export function packedPercent(scanned: number, ordered: number): number {
  return ordered > 0 ? Math.floor((scanned * 100) / ordered) : 0;
}
