import type { WarehouseOption } from "@/components/domain/warehouse";
import type { Paginated } from "@/lib/types";

export type PickBatchStatus = "picking" | "sorting" | "done" | "cancelled";

export interface PersonRef {
  id: number;
  name: string;
}

export interface PickBatch {
  id: number;
  code: string;
  status: PickBatchStatus;
  status_label: string;
  warehouse_id: number;
  note: string | null;
  created_at: string;
  picked_at: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  warehouse?: { id: number; name: string; code?: string } | null;
  user?: PersonRef | null;
  picker?: PersonRef | null;
  sorter?: PersonRef | null;
}

export interface PickBatchRow extends PickBatch {
  orders_count: number;
  orders_sorted_count: number;
  items_sum_quantity: number | string | null;
  items_sum_picked_quantity: number | string | null;
}

export interface PickBatchesIndex {
  batches: Paginated<PickBatchRow>;
  statuses: Record<string, string>;
  counts: { picking: number; sorting: number };
  warehouses: WarehouseOption[];
  ready_orders: number;
}

export interface CandidateOrder {
  id: number;
  tracking_number: string;
  order_number: string | null;
  marketplace: string | null;
  store_name: string | null;
  courier: string | null;
  ship_by: string | null;
  is_priority: boolean;
  units: number;
  skus: number;
  summary: string;
}

export interface PickBatchCreate {
  warehouses: WarehouseOption[];
  warehouse_id: number;
  max_orders: number;
  total: number;
  ready_total: number;
  limit: number;
  deadlines: Record<string, string>;
  marketplaces: string[];
  couriers: string[];
  orders: CandidateOrder[];
}

export interface PickItem {
  id: number;
  product_id: number;
  sku: string | null;
  name: string | null;
  unit: string | null;
  barcode: string | null;
  image_url: string | null;
  location_id: number | null;
  location_code: string | null;
  /** Saran batch ambil (modul Batch & Kedaluwarsa), mis. "B-01 exp 01/02/27 (5)". */
  lot_label?: string | null;
  sequence: number;
  quantity: number;
  picked_quantity: number;
  short_quantity: number;
  remaining: number;
}

export interface BatchOrderLine {
  product_id: number;
  sku: string | null;
  name: string | null;
  unit: string | null;
  quantity: number;
  sorted_quantity: number;
}

export interface BatchOrder {
  id: number;
  slot: number;
  sorted: boolean;
  sorted_at: string | null;
  shipment_order_id: number;
  tracking_number: string | null;
  order_number: string | null;
  marketplace: string | null;
  store_name: string | null;
  courier: string | null;
  buyer_name: string | null;
  ship_by: string | null;
  is_priority: boolean;
  cancelled: boolean;
  shipped: boolean;
  outbound_id: number | null;
  units: number;
  sorted_units: number;
  lines: BatchOrderLine[];
}

export interface BatchProgress {
  lines: number;
  lines_done: number;
  quantity: number;
  picked: number;
  short: number;
  orders: number;
  orders_sorted: number;
  orders_cancelled: number;
  sort_quantity: number;
  sorted: number;
}

export interface Leftover {
  product_id: number;
  sku: string | null;
  name: string | null;
  unit: string | null;
  quantity: number;
  locations: string;
}

export interface BatchState {
  batch: PickBatch;
  items: PickItem[];
  orders: BatchOrder[];
  progress: BatchProgress;
  leftovers: Leftover[];
  settings: { require_location_scan: boolean; locations_enabled: boolean; allow_quantity: boolean };
}

/** Warna badge status gelombang. */
export function statusTone(status: PickBatchStatus) {
  return ({ picking: "info", sorting: "warning", done: "success", cancelled: "danger" } as const)[status] ?? "neutral";
}

export function percent(part: number, whole: number): number {
  return whole > 0 ? Math.round((part / whole) * 100) : 0;
}
