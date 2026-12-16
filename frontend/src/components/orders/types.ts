/** Bentuk data resi/pesanan marketplace dari Laravel (ShipmentOrder + frontendAttributes). */

export type OrderStage = "belum-qc" | "serah-terima" | "dikirim" | "batal";

export interface ShipmentItemRow {
  id: number;
  sku: string;
  product_name: string | null;
  quantity: number;
  product_id: number | null;
  product?: { id: number; sku: string; name: string; image_url?: string | null } | null;
}

export interface ShipmentImportRef {
  id: number;
  filename: string;
  source?: string | null;
  created_at: string;
  order_count?: number;
}

export interface OutboundRef {
  id: number;
  code: string;
  status: string;
  posted_at?: string | null;
}

export interface ShipmentOrderRow {
  id: number;
  shipment_import_id: number | null;
  tracking_number: string;
  order_number: string | null;
  marketplace: string | null;
  store_name: string | null;
  buyer_name: string | null;
  order_status: string | null;
  courier: string | null;
  shipping_method: string | null;
  buyer_note: string | null;
  order_date: string | null;
  paid_at: string | null;
  created_at: string;
  cancelled_at: string | null;
  cancellation_reason: string | null;
  is_preorder: boolean | null;
  po_days: number | null;
  ship_by: string | null;
  computed_ship_by: string | null;
  ship_by_source: string | null;
  is_priority: boolean | null;
  stock_status: string | null;
  stock_note: string | null;
  items?: ShipmentItemRow[];
  import?: ShipmentImportRef | null;
  outbound?: OutboundRef | null;
  // frontendAttributes (null bila relasinya tidak dimuat)
  stage?: OrderStage | null;
  stage_label?: string | null;
  stage_detail?: string | null;
  is_cancelled?: boolean;
  is_cancelled_by_hand?: boolean;
  cancellation_detail?: string;
  cancellation_blocker?: string | null;
  is_open?: boolean | null;
  is_ship_by_locked?: boolean;
  differs_from_tiktok?: boolean;
  deadline_state?: { text: string; tone: string } | null;
  order_kind?: string;
  ready_label?: string | null;
  total_quantity?: number | null;
  unmatched_skus?: string[] | null;
  is_fully_matched?: boolean | null;
}

export interface DateRangeValue {
  from: string | null;
  to: string | null;
}
