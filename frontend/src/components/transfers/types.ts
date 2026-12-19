import type { WarehouseOption, WarehouseRef } from "@/components/domain/warehouse";
import type { PersonRef } from "@/components/inbounds/types";
import type { Paginated } from "@/lib/types";
import type { TransferCarton } from "./carton-scan";

/** Barang pada dokumen pindah stok. */
export interface TransferProduct {
  id: number;
  sku: string;
  name: string;
  unit: string;
  stock?: number;
  image_url?: string | null;
}

export interface TransferItem {
  id: number;
  product_id: number;
  quantity: number;
  product: TransferProduct | null;
}

export interface TransferRow {
  id: number;
  code: string;
  date: string;
  status: "draft" | "posted" | string;
  status_label: string;
  is_editable: boolean;
  note: string | null;
  from_warehouse_id: number;
  to_warehouse_id: number;
  from_warehouse?: WarehouseRef | null;
  to_warehouse?: WarehouseRef | null;
  user?: PersonRef | null;
  poster?: PersonRef | null;
  posted_at?: string | null;
  created_at?: string | null;
  items_count?: number;
  items_sum_quantity?: number | string | null;
  /** Koli yang discan ikut pindah. */
  carton_links?: Array<{ id: number; carton_id: number; carton: TransferCarton | null }>;
}

export interface TransfersIndex {
  transfers: Paginated<TransferRow>;
  warehouses: WarehouseOption[];
}

export interface TransferShow {
  transfer: TransferRow & { items: TransferItem[] };
  /** product_id → saldo gudang asal & tujuan saat ini. */
  balances: Record<string, { from: number; to: number }> | unknown[];
  /** Modul Lokasi Rak: product_id → rak ambil di gudang asal (selama draf). */
  pick_locations?: Record<string, string> | unknown[];
  pick_lots?: Record<string, string> | unknown[];
  measure?: import("@/lib/measure").MeasureTotal | null;
}

export interface TransferFormData {
  transfer: (TransferRow & { items: TransferItem[] }) | null;
  code: string;
  warehouses: WarehouseOption[];
  products: TransferProduct[];
  /** product_id → warehouse_id → saldo layak jual. Array kosong bila tidak ada. */
  warehouse_stocks: Record<string, Record<string, number>> | unknown[];
}

export function asMap<T>(value: Record<string, T> | unknown[] | null | undefined): Record<string, T> {
  return value && !Array.isArray(value) ? value : {};
}
