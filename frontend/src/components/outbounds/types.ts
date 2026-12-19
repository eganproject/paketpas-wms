import type { ProductRow } from "@/components/domain/product";
import type { WarehouseOption } from "@/components/domain/warehouse";
import type { ApprovalDocument } from "@/components/inbounds/types";
import type { Paginated } from "@/lib/types";

export interface BundleLine {
  product_id: number;
  sku: string;
  name: string;
  quantity: number;
}

export interface OutboundBundleRow {
  id?: number;
  bundle_id: number;
  quantity: number;
  composition: BundleLine[];
  bundle?: ProductRow | null;
}

export interface OutboundItem {
  id: number;
  product_id: number;
  quantity: number;
  scanned_quantity: number;
  note: string | null;
  is_fully_scanned: boolean;
  remaining_to_scan: number;
  product: ProductRow | null;
}

export interface ShipmentOrderRef {
  id: number;
  order_number: string | null;
  marketplace: string | null;
  store_name?: string | null;
  buyer_name?: string | null;
  courier?: string | null;
  cancelled_at?: string | null;
}

export interface OutboundRow extends ApprovalDocument {
  type: "regular" | "marketplace" | string;
  recipient: string | null;
  tracking_number: string | null;
  sale_amount: string | number | null;
  resi_verified_at: string | null;
  reversed_at: string | null;
  shipment_order_id: number | null;
  items_count?: number;
  items_sum_quantity?: number | null;
  items_sum_scanned_quantity?: number | null;
  is_marketplace: boolean;
  is_resi_verified: boolean;
  /** Dikemas lewat QC Kemas (pesanan marketplace, atau Penjualan Manual yang sudah discan di sana). */
  uses_packing_flow?: boolean;
  /** Yang tertulis di label: nomor resi, atau nomor dokumen Penjualan Manual. */
  packing_code?: string;
  was_reversed: boolean;
  document_label: string;
  marketplace: string | null;
  is_order_cancelled: boolean | null;
  stage: string | null;
  stage_label: string | null;
  stage_variant: string | null;
  total_quantity: number | null;
  total_scanned: number | null;
  scan_percentage: number | null;
  is_fully_scanned: boolean | null;
  posting_blockers: string[] | null;
  is_ready_to_post: boolean | null;
  items?: OutboundItem[];
  bundles?: OutboundBundleRow[];
  shipment_order?: ShipmentOrderRef | null;
}

export interface StageInfo {
  label: string;
  variant: string;
  icon: string;
}

export interface OutboundsIndex {
  outbounds: Paginated<OutboundRow>;
  warehouses?: WarehouseOption[];
  stages?: Record<string, StageInfo>;
  stage_counts?: Record<string, number> | [];
}

export interface OutboundShow {
  outbound: OutboundRow & { items: OutboundItem[]; bundles: OutboundBundleRow[] };
  /** Modul Lokasi Rak: product_id → saran rak ambil (selama belum diproses). */
  pick_locations?: Record<string, { label?: string; short?: number }> | unknown[];
  /** Modul Batch & Kedaluwarsa: batch yang akan terpotong saat dikirim. */
  pick_lots?: Record<string, { label?: string }> | unknown[];
  measure?: import("@/lib/measure").MeasureTotal | null;
}

/** Produk di katalog form barang keluar (withBundleAvailability + bundleComponents). */
export type OutboundProduct = ProductRow & { bundle_components?: Array<{ id: number; component_id: number; quantity: number }> };

export interface OutboundFormData {
  outbound: (OutboundRow & { items: OutboundItem[]; bundles: OutboundBundleRow[] }) | null;
  code: string;
  products: OutboundProduct[];
  defaultType: string;
  warehouses?: WarehouseOption[];
  loose_items?: Array<{ product_id: number; quantity: number; note: string | null }>;
}

/** OutboundScanService::progress. */
export interface ScanProgress {
  resi_verified: boolean;
  total: number;
  scanned: number;
  percentage: number;
  ready: boolean;
  items: Array<{ id: number; scanned: number; quantity: number; completed: boolean }>;
  bundles: Array<{ sku: string | null; name: string | null; quantity: number; composition: BundleLine[] }>;
}

export interface ScanPageData {
  outbound: OutboundRow & { items: OutboundItem[]; bundles: OutboundBundleRow[] };
  progress: ScanProgress;
}

export interface ScanResult {
  message: string;
  progress: ScanProgress;
}
