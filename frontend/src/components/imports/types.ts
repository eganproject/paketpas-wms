export interface ShipmentImportRow {
  id: number;
  filename: string;
  source: string | null;
  row_count: number;
  order_count: number;
  item_count: number;
  unmatched_sku_count: number;
  failed_row_count: number;
  skipped_count: number;
  detected_columns: string[] | null;
  created_at: string;
  user?: { id: number; name: string } | null;
  failure_summary?: Array<{ reason: string; total: number }>;
}

export function sourceLabel(source: string | null | undefined): string {
  return source === "shopee" ? "Shopee" : "TikTok Shop";
}
