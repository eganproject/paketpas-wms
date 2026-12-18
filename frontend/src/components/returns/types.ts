import type { ApprovalDoc, PersonRef } from "@/components/adjustments/shared";

export interface ReturnItem {
  id: number;
  product_id: number;
  quantity: number;
  good_quantity: number;
  damaged_quantity: number;
  missing_quantity: number;
  is_checked: boolean;
  condition_summary: string;
  note: string | null;
  product?: { id: number; sku: string; name: string; unit: string } | null;
  /** Batch & kedaluwarsa (modul Batch & Kedaluwarsa), opsional. */
  lot_code?: string | null;
  expiry_date?: string | null;
}

export interface ForeignItem {
  id: number;
  description: string;
  quantity: number;
  photo_url: string | null;
  created_at: string | null;
}

export interface ReturnReceipt extends ApprovalDoc {
  date: string;
  type: "regular" | "marketplace";
  sender: string;
  marketplace: string | null;
  tracking_number: string | null;
  reference: string | null;
  reason: string | null;
  note: string | null;
  resi_verified_at: string | null;
  /** Draf buatan mesin yang kondisi barangnya belum diperiksa orang. */
  condition_pending?: boolean;
  foreign_status: string | null;
  foreign_note: string | null;
  foreign_updated_at: string | null;
  is_marketplace: boolean;
  is_resi_verified: boolean;
  requires_resi_scan: boolean;
  foreign_status_label: string | null;
  foreign_status_variant: string | null;
  items_sum_quantity?: number | string | null;
  total_quantity?: number | null;
  good_quantity?: number | null;
  damaged_quantity?: number | null;
  missing_quantity?: number | null;
  foreign_quantity?: number | null;
  posting_blockers?: string[] | null;
  created_at: string;
  user?: PersonRef | null;
  items?: ReturnItem[];
  foreign_items?: ForeignItem[];
}

export const FOREIGN_STATUSES = [
  { value: "open", label: "Belum ditindak" },
  { value: "claimed", label: "Diajukan klaim" },
  { value: "done", label: "Selesai" },
];
