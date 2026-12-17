import type { Paginated } from "@/lib/types";

/** Toko seperti dikirim ListingStudioController::accounts(). */
export interface StudioAccount {
  id: number;
  name: string;
  channel: string;
  channel_label: string;
  usable: boolean;
  supported: boolean;
  listings: number;
}

export interface StudioSource {
  ref: string;
  title: string | null;
  sku: string | null;
  category: string | null;
  variant_count: number;
  image_url: string | null;
  min_price: string | number | null;
  max_price: string | number | null;
  stock?: number | null;
  mapped?: number;
  has_weight: boolean | null;
  published_to: Array<{ account_id: number; account: string | null; external_product_id: string }>;
}

export interface StudioIssue {
  level: "error" | "warning";
  message: string;
}

export interface PreviewRow {
  ref: string;
  target_account_id: number | null;
  title: string;
  description?: string;
  image_url?: string | null;
  image_count?: number;
  category_key?: string;
  category_label?: string | null;
  category_name?: string | null;
  variant_count?: number;
  tiers?: string[];
  skus?: Array<{ label: string; sku: string | null; price: number | null; stock: number }>;
  price_min?: number | null;
  price_max?: number | null;
  stock_total?: number;
  weight_grams?: number | null;
  dimensions?: { length?: number | null; width?: number | null; height?: number | null } | null;
  issues?: StudioIssue[];
  ok?: boolean;
  error?: string;
}

export interface CategoryAttributeValue {
  id?: string;
  name: string;
}

export interface MappedAttribute {
  id: string;
  name: string;
  values: CategoryAttributeValue[];
}

export interface PreviewCategory {
  source_key: string;
  source_label: string;
  channel: string;
  account_id: number;
  count: number;
  same_channel: boolean;
  map: { target_category_id: string; target_category_name: string | null; attributes: MappedAttribute[] | null } | null;
}

export interface PrepareResult {
  rows: PreviewRow[];
  categories: PreviewCategory[];
  waiting: string[];
}

export interface CategorySpec {
  id: string;
  name: string;
  required: boolean;
  type: "select" | "multi" | "text" | "number" | string;
  values: Array<{ id: string; name: string }>;
  units?: string[];
}

export interface StudioOptions {
  price_adjust: string;
  price_round: string;
  stock_mode: "paketpas" | "source" | "zero";
  listed: boolean;
  save_master: boolean;
}

export interface Overrides {
  title?: string;
  description?: string;
  weight_grams?: number | string;
  length_cm?: number | string;
  width_cm?: number | string;
  height_cm?: number | string;
}

export interface BatchRow {
  id: number;
  mode: "create" | "update";
  mode_label: string;
  source_type: "paketpas" | "account";
  status: "queued" | "running" | "done";
  status_label: string;
  total: number;
  succeeded: number;
  failed: number;
  skipped: number;
  created_at: string;
  started_at: string | null;
  finished_at: string | null;
  target_account?: { id: number; name: string; channel: string } | null;
  source_account?: { id: number; name: string; channel: string } | null;
  creator?: { id: number; name: string } | null;
}

export interface StudioIndex {
  batches: Paginated<BatchRow>;
  accounts: StudioAccount[];
  stats: { running: number; published: number; failed_30d: number; success_30d: number };
  statusLabels: Record<string, string>;
  maxItems: number;
  prepareChunk: number;
  canPublish: boolean;
}

export interface PublicationRow {
  id: number;
  account: { id: number; name: string; channel: string } | null;
  external_product_id: string;
  title: string;
  master_title: string | null;
  image_url: string | null;
  source_ref: string;
  synced_at: string | null;
  missing: boolean;
  changed: boolean;
}

export const BATCH_TONES: Record<string, "neutral" | "info" | "success"> = { queued: "neutral", running: "info", done: "success" };
export const ITEM_TONES: Record<string, "neutral" | "info" | "success" | "danger" | "warning"> = {
  pending: "neutral",
  processing: "info",
  success: "success",
  failed: "danger",
  skipped: "warning",
};
