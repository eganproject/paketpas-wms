import type { ApprovalDoc, PersonRef } from "@/components/adjustments/shared";

export interface Opname extends ApprovalDoc {
  date: string;
  scope: string;
  scope_value: string | null;
  scope_label: string;
  note: string | null;
  created_at: string;
  user?: PersonRef | null;
  items_count?: number;
  counted_items_count?: number;
}

export interface OpnameItem {
  id: number;
  product_id: number;
  /** Tidak dikirim selama selisih masih ditutup. */
  system_quantity?: number;
  counted_quantity: number | null;
  damaged_quantity: number;
  applied_difference?: number | null;
  counted_at: string | null;
  note: string | null;
  is_counted: boolean;
  difference: number | null;
  applied_differently: boolean | null;
  counter?: PersonRef | null;
  product: { id: number; sku: string; barcode: string | null; name: string; unit: string; location: string | null; category: string | null } | null;
}

export interface OpnameProgress {
  total: number;
  counted: number;
  mine: number;
  remaining: number;
  percentage: number;
  counters: Array<{ name: string; counted: number }>;
}

/** Kartu barang dari stasiun hitung (OpnameCountService::card). */
export interface StationCard {
  item_id: number | null;
  product_id: number;
  sku: string;
  name: string;
  unit: string;
  location: string | null;
  category: string | null;
  counted: number | null;
  damaged: number;
  counted_at: string | null;
  counted_by: string | null;
  counted_by_me: boolean;
}
