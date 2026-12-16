import type { ProductRow } from "@/components/domain/product";
import type { PersonRef, SupplierRef } from "@/components/inbounds/types";
import type { Paginated } from "@/lib/types";

export interface CartonEvent {
  id: number;
  type: string;
  type_label: string;
  note: string | null;
  meta: Record<string, unknown> | null;
  created_at: string | null;
  user?: PersonRef | null;
}

/** Koli seperti dikirim Laravel (model Carton + frontendAttributes). */
export interface CartonRow {
  id: number;
  code: string;
  product_id: number;
  warehouse_id?: number | null;
  warehouse?: { id: number; code?: string; name: string } | null;
  quantity: number;
  inbound_id: number | null;
  sequence: number;
  sequence_total: number;
  status: "sealed" | "opened" | string;
  status_label: string;
  is_sealed: boolean;
  scan_url: string;
  opened_at: string | null;
  labels_printed_at: string | null;
  created_at: string | null;
  product?: (Pick<ProductRow, "id" | "sku" | "name" | "unit"> & Partial<ProductRow>) | null;
  inbound?: {
    id: number;
    code: string;
    date: string;
    reference?: string | null;
    approved_at?: string | null;
    posted_at?: string | null;
    supplier?: SupplierRef | null;
    user?: PersonRef | null;
    approver?: PersonRef | null;
  } | null;
  inbound_item?: { id: number; carton_quantity: number; units_per_carton: number | null; loose_quantity: number; damaged_quantity: number; note: string | null } | null;
  events?: CartonEvent[];
}

export interface CartonsIndex {
  cartons: Paginated<CartonRow>;
  /** Kosong bila hanya ada satu gudang. */
  warehouses?: Array<{ id: number; name: string }>;
  status_counts?: Record<string, number> | [];
}

export interface CartonShow {
  carton: CartonRow;
}

/** Nama barang lengkap dengan varian. */
export function cartonProductName(carton: CartonRow): string {
  const product = carton.product;
  if (!product) return "Barang terhapus";
  if (product.is_variant && product.group?.name) return `${product.group.name}${product.variant_label ? ` · ${product.variant_label}` : ""}`;
  return product.name;
}
