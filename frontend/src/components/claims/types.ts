import type { BadgeTone } from "@/components/ui/badge";

export type ClaimStatus = "draft" | "submitted" | "approved" | "rejected" | "paid" | "cancelled";

export interface ClaimAccount {
  id: number;
  name: string;
  channel: string;
}

export interface ClaimItem {
  id?: number;
  product_id: number | null;
  description: string | null;
  quantity: number;
  /** Tidak ada bila pengguna tanpa izin data harga jual. */
  unit_value?: string | number | null;
  product?: { id: number; sku: string; name: string; unit: string } | null;
}

export interface ClaimAttachment {
  id: number;
  kind: "photo" | "video" | "document";
  kind_label: string;
  original_name: string;
  mime: string | null;
  size: number;
  note: string | null;
  url: string;
  created_at: string;
  user?: { id: number; name: string } | null;
}

export interface ClaimEvent {
  id: number;
  from_status: ClaimStatus | null;
  to_status: ClaimStatus | null;
  to_label: string | null;
  note: string | null;
  created_at: string;
  user?: { id: number; name: string } | null;
}

export interface Claim {
  id: number;
  code: string;
  type: string;
  type_label: string;
  party: string;
  party_label: string;
  status: ClaimStatus;
  status_label: string;
  is_open: boolean;
  is_overdue: boolean;
  next_statuses: ClaimStatus[];
  channel_account_id: number | null;
  channel_order_id: number | null;
  channel_return_id: number | null;
  return_receipt_id: number | null;
  shipment_order_id: number | null;
  external_order_id: string | null;
  tracking_number: string | null;
  courier: string | null;
  external_claim_ref: string | null;
  incident_date: string | null;
  deadline_date: string | null;
  description: string | null;
  claimed_amount?: string | number | null;
  approved_amount?: string | number | null;
  received_amount?: string | number | null;
  received_date: string | null;
  resolution_note: string | null;
  submitted_at: string | null;
  resolved_at: string | null;
  created_at: string;
  attachments_count?: number;
  account?: ClaimAccount | null;
  items?: ClaimItem[];
  attachments?: ClaimAttachment[];
  events?: ClaimEvent[];
  user?: { id: number; name: string } | null;
  return_receipt?: { id: number; code: string; status: string; date: string } | null;
  channel_return?: { id: number; external_return_id: string; status: string; reason: string | null; link_status: string; tracking_number: string | null } | null;
}

export interface ClaimCandidate {
  key: string;
  kind: "return_overdue" | "transit_overdue" | "return_problem";
  kind_label: string;
  id: number;
  since: string | null;
  days: number | null;
  account?: ClaimAccount | null;
  marketplace?: string | null;
  external_order_id: string | null;
  tracking_number: string | null;
  courier: string | null;
  detail: string;
  document: { code: string; status: string; id?: number } | null;
  estimated_value?: number | null;
}

export interface ClaimDraft {
  type: string;
  party: string;
  channel_account_id: number | null;
  channel_order_id?: number | null;
  channel_return_id?: number | null;
  return_receipt_id?: number | null;
  shipment_order_id?: number | null;
  external_order_id: string | null;
  tracking_number: string | null;
  courier: string | null;
  external_claim_ref?: string | null;
  incident_date: string | null;
  deadline_date: string | null;
  description: string | null;
  claimed_amount?: string | number | null;
}

export interface CatalogItem {
  id: number;
  sku: string;
  name: string;
  unit: string;
  barcode?: string | null;
}

export interface ClaimPrefill {
  draft: ClaimDraft;
  items: ClaimItem[];
  found?: boolean;
  products: CatalogItem[];
  typeLabels: Record<string, string>;
  partyLabels: Record<string, string>;
  accounts: ClaimAccount[];
}

export const STATUS_TONES: Record<ClaimStatus, BadgeTone> = {
  draft: "warning",
  submitted: "info",
  approved: "purple",
  rejected: "danger",
  paid: "success",
  cancelled: "neutral",
};

export const KIND_TONES: Record<ClaimCandidate["kind"], BadgeTone> = {
  return_overdue: "warning",
  transit_overdue: "danger",
  return_problem: "purple",
};

/** Label tombol untuk pindah ke status berikutnya. */
export const STATUS_ACTIONS: Record<ClaimStatus, string> = {
  submitted: "Catat sudah diajukan",
  approved: "Disetujui",
  paid: "Dana diterima",
  rejected: "Ditolak",
  draft: "Kembalikan ke persiapan",
  cancelled: "Batalkan klaim",
};

export function formatSize(bytes: number): string {
  if (bytes >= 1024 * 1024) return `${(bytes / 1024 / 1024).toFixed(1).replace(".", ",")} MB`;
  if (bytes >= 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${bytes} B`;
}
