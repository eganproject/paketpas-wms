import type { WarehouseOption } from "@/components/domain/warehouse";
import type { Paginated } from "@/lib/types";

export type ExpiryStatus = "expired" | "near" | "ok" | "none";

export interface LotRow {
  id: number;
  warehouse_id: number;
  product_id: number;
  lot_code: string;
  expiry_date: string | null;
  received_at: string | null;
  unit_cost?: number | null;
  stock: number;
  damaged_stock: number;
  expiry_status: ExpiryStatus;
  expiry_status_label: string;
  days_to_expiry: number | null;
  warehouse?: { id: number; code?: string; name: string } | null;
  product?: { id: number; sku: string; name: string; unit: string; image_url?: string | null } | null;
}

export interface LotsIndex {
  lots: Paginated<LotRow>;
  warehouses?: WarehouseOption[];
  method: "fifo" | "fefo" | "lifo";
  method_label: string;
  costing: "average" | "lot";
  near_days: number;
  stats: { lots: number; expired_lots: number; expired_units: number; near_lots: number; near_units: number };
}

export interface LotMovement {
  id: number;
  bucket: "good" | "damaged" | string;
  quantity: number;
  balance_after: number;
  description: string | null;
  created_at: string;
  user?: { id: number; name: string } | null;
  reference_code?: string | null;
  reference_url?: string | null;
}

export interface LotShow {
  lot: LotRow;
  source_code: string | null;
  source_url: string | null;
  movements: LotMovement[];
}

/** Saran batch ambil (LotLedger::suggest). */
export interface LotSuggestion {
  lots: Array<{ id: number; code: string; expiry_date: string | null; expired: boolean; quantity: number }>;
  unlotted: number;
  short: number;
  label?: string;
}

export const METHOD_SHORT: Record<string, string> = { fifo: "FIFO", fefo: "FEFO", lifo: "LIFO" };

export function expiryTone(status: ExpiryStatus | string | null | undefined) {
  switch (status) {
    case "expired":
      return "danger" as const;
    case "near":
      return "warning" as const;
    case "ok":
      return "success" as const;
    default:
      return "neutral" as const;
  }
}

/** Sisa hari dalam kata: "lewat 3 hari", "hari ini", "12 hari lagi". */
export function daysLabel(days: number | null | undefined): string {
  if (days === null || days === undefined) return "";
  if (days < 0) return `lewat ${Math.abs(days)} hari`;
  if (days === 0) return "hari ini";
  return `${days} hari lagi`;
}
