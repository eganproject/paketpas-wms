import type { ProductRow } from "@/components/domain/product";
import type { WarehouseOption, WarehouseRef } from "@/components/domain/warehouse";
import type { Paginated } from "@/lib/types";

/** Orang yang tercatat pada dokumen (dibuat, diajukan, disetujui, ditolak). */
export interface PersonRef {
  id: number;
  name: string;
}

export type ApprovalStatus = "draft" | "pending" | "rejected" | "posted";

/** Kolom bersama dokumen dengan alur persetujuan (HasApprovalWorkflow). */
export interface ApprovalDocument {
  id: number;
  warehouse_id?: number | null;
  warehouse?: WarehouseRef | null;
  code: string;
  date: string;
  status: ApprovalStatus | string;
  note: string | null;
  status_label: string;
  status_variant: "neutral" | "warning" | "danger" | "success" | string;
  is_editable: boolean;
  is_draft: boolean;
  is_pending: boolean;
  is_rejected: boolean;
  is_posted: boolean;
  submitted_at?: string | null;
  approved_at?: string | null;
  rejected_at?: string | null;
  rejection_reason?: string | null;
  created_at?: string | null;
  user?: PersonRef | null;
  submitter?: PersonRef | null;
  approver?: PersonRef | null;
  rejecter?: PersonRef | null;
}

export interface SupplierRef {
  id: number;
  code: string;
  name: string;
  is_active?: boolean;
}

export interface InboundItem {
  id: number;
  product_id: number;
  quantity: number;
  carton_quantity?: number;
  units_per_carton?: number | null;
  loose_quantity?: number;
  damaged_quantity: number;
  good_quantity: number;
  note: string | null;
  product: ProductRow | null;
  /** Lokasi rak tujuan (modul Lokasi Rak). */
  location_id?: number | null;
  location?: { id: number; code: string } | null;
  /** Batch & kedaluwarsa (modul Batch & Kedaluwarsa). */
  lot_code?: string | null;
  expiry_date?: string | null;
}

export interface InboundRow extends ApprovalDocument {
  supplier_id: number | null;
  reference: string | null;
  items_count?: number;
  items_sum_quantity?: number | null;
  total_quantity: number | null;
  damaged_quantity?: number | null;
  carton_quantity?: number | null;
  cartons_count?: number;
  supplier?: SupplierRef | null;
  items?: InboundItem[];
}

export interface InboundsIndex {
  inbounds: Paginated<InboundRow>;
  warehouses?: WarehouseOption[];
  status_counts?: Record<string, number> | [];
}

export interface InboundShow {
  inbound: InboundRow & { items: InboundItem[] };
  /** Total berat & volume (docs/BERAT-DIMENSI.md). */
  measure?: import("@/lib/measure").MeasureTotal | null;
}

/** Retur ke pemasok yang belum diganti (InboundController::openSupplierReturns). */
export interface OpenReturn {
  code: string;
  url: string;
  status: string;
  units: number;
}

export interface InboundFormData {
  inbound: (InboundRow & { items: InboundItem[] }) | null;
  code: string;
  products: ProductRow[];
  suppliers: SupplierRef[];
  openReturns: Record<string, OpenReturn[]> | [];
  warehouses?: WarehouseOption[];
  /** Lokasi rak aktif semua gudang (kosong bila modul Lokasi Rak mati). */
  locations?: import("@/components/locations/types").LocationOption[] | [];
}

/** Warna badge dari statusVariant() Laravel. */
export function statusTone(variant: string | null | undefined) {
  switch (variant) {
    case "success":
      return "success" as const;
    case "warning":
      return "warning" as const;
    case "danger":
      return "danger" as const;
    case "dark":
      return "dark" as const;
    case "info":
      return "info" as const;
    default:
      return "neutral" as const;
  }
}

/** Ubah { } atau [ ] kosong dari Laravel menjadi objek. */
export function asRecord<T>(value: Record<string, T> | T[] | null | undefined): Record<string, T> {
  return value && !Array.isArray(value) ? value : {};
}

/**
 * Tanggal dokumen untuk kolom input date, "YYYY-MM-DD" waktu Jakarta.
 *
 * Laravel mengirim kolom date sebagai tengah malam Jakarta dalam UTC
 * ("2026-12-15T17:00:00Z" = 16 Desember), jadi tidak bisa dipotong begitu saja.
 */
export function inputDate(value: string | null | undefined): string | null {
  if (!value) return null;
  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return value;
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value.slice(0, 10);
  return new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Jakarta", year: "numeric", month: "2-digit", day: "2-digit" }).format(date);
}
