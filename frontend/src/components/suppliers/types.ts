import type { InboundRow } from "@/components/inbounds/types";
import type { Paginated } from "@/lib/types";

export interface SupplierRow {
  id: number;
  code: string;
  name: string;
  contact_name: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  note: string | null;
  is_active: boolean;
  inbounds_count?: number;
  created_at?: string | null;
}

export interface SuppliersIndex {
  suppliers: Paginated<SupplierRow>;
}

/** SupplierController::returnSummary (hanya untuk yang boleh melihat barang rusak). */
export interface ReturnSummary {
  open: number;
  late: number;
  waiting: number;
  sent: number;
  replaced: number;
  rejected: number;
  rejected_rate: number | null;
  average_days: number | null;
}

export interface SupplierShow {
  supplier: SupplierRow;
  inbounds: Paginated<InboundRow>;
  returnSummary: ReturnSummary | null;
}

export interface SupplierFormData {
  code: string;
  supplier?: SupplierRow;
}
