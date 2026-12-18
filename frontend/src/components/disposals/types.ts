import type { ApprovalDoc, PersonRef } from "@/components/adjustments/shared";

export interface DisposalProduct {
  id: number;
  sku: string;
  name: string;
  unit: string;
  barcode?: string | null;
  category?: string | null;
  stock: number;
  damaged_stock: number;
}

export interface DisposalItem {
  id: number;
  product_id: number;
  quantity: number;
  replaced_quantity: number;
  rejected_quantity: number;
  cancelled_quantity: number;
  outstanding_quantity: number;
  product?: DisposalProduct | null;
  /** Batch asal (modul Batch & Kedaluwarsa). */
  lot?: { id: number; lot_code: string; expiry_date: string | null } | null;
}

export interface DisposalOutput {
  id: number;
  product_id: number;
  quantity: number;
  product?: DisposalProduct | null;
}

export interface Replacement {
  id: number;
  date: string;
  note: string | null;
  user?: PersonRef | null;
  items?: Array<{ id: number; quantity: number; product?: { id: number; name: string } | null }>;
}

export interface Disposal extends ApprovalDoc {
  date: string;
  bucket: "good" | "damaged";
  action: string;
  note: string | null;
  supplier_id: number | null;
  return_status: string | null;
  shipped_at: string | null;
  courier: string | null;
  tracking_number: string | null;
  closed_at: string | null;
  close_note: string | null;
  bucket_label: string;
  is_from_damaged: boolean;
  action_label: string;
  leaves_the_warehouse: boolean;
  posted_summary: string;
  tracks_supplier_return: boolean;
  return_status_label: string | null;
  return_status_variant: string | null;
  is_return_unsent: boolean;
  is_return_sent: boolean;
  is_return_done: boolean;
  is_return_cancelled: boolean;
  is_return_closed: boolean;
  days_with_supplier: number | null;
  total_quantity: number | null;
  replaced_quantity: number | null;
  rejected_quantity: number | null;
  outstanding_quantity: number | null;
  posting_blockers?: string[] | null;
  is_rework?: boolean;
  output_quantity?: number | null;
  outputs?: DisposalOutput[];
  items_count?: number;
  items_sum_quantity?: number | string | null;
  user?: PersonRef | null;
  supplier?: { id: number; name: string } | null;
  closer?: PersonRef | null;
  items?: DisposalItem[];
  replacements?: Replacement[];
}

export const DISPOSAL_ACTIONS: Record<string, string> = {
  dibuang: "Dibuang / dimusnahkan",
  dikembalikan: "Dikembalikan ke pemasok",
  diperbaiki: "Diperbaiki jadi layak jual",
  dirakit_ulang: "Dirakit ulang jadi barang bagus",
  ditandai_rusak: "Dipindahkan ke stok karantina",
};

export const RETURN_STATUSES: Record<string, string> = {
  belum_dikirim: "Belum dikirim",
  dikirim: "Dikirim, menunggu pemasok",
  selesai: "Selesai",
  batal: "Batal dikirim",
};

/** Tindakan yang masuk akal bagi saldo asal (DamagedDisposal::actionsFor). */
export function actionsFor(bucket: string) {
  const shared = ["dibuang", "dikembalikan"];
  return (bucket === "good" ? [...shared, "ditandai_rusak"] : [...shared, "diperbaiki", "dirakit_ulang"]).map((value) => ({ value, label: DISPOSAL_ACTIONS[value] }));
}

export function actionDescription(action: string) {
  if (action === "diperbaiki") return "Unit yang sama pindah ke stok layak jual, tetap di gudang.";
  if (action === "dirakit_ulang") return "Beberapa unit (boleh beda SKU) digabung jadi barang bagus, SKU sama atau SKU lain. Bahannya habis, hasilnya masuk stok layak jual.";
  if (action === "ditandai_rusak") return "Unitnya pindah ke stok karantina, tetap di gudang.";
  return "Unitnya keluar dari gudang untuk selamanya.";
}
