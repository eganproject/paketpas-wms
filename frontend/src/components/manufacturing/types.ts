import type { WarehouseOption } from "@/components/domain/warehouse";
import type { Paginated } from "@/lib/types";
import type { OptionRow } from "./kit";

export interface UserRef {
  id: number;
  name: string;
}

export interface MaterialRow {
  id: number;
  code: string;
  name: string;
  category: string | null;
  unit: string;
  stock: number;
  min_stock: number;
  cost?: number;
  total_cost?: number;
  note: string | null;
  is_active: boolean;
  is_low: boolean;
  /** Saldo di gudang yang disaring (hanya bila saringan gudang aktif). */
  warehouse_stock?: number;
}

export interface MaterialMovementRow {
  id: number;
  date: string;
  type: "in" | "out";
  quantity: number;
  balance_after: number;
  unit_cost?: number;
  total_cost?: number;
  description: string | null;
  source_label: string | null;
  source_url: string | null;
  signed_quantity: number;
  warehouse_id?: number | null;
  warehouse_balance_after?: number | null;
  warehouse?: { id: number; name: string } | null;
  user?: UserRef | null;
  material?: { id: number; code: string; name: string; unit: string } | null;
}

export interface MaterialsIndex {
  materials: Paginated<MaterialRow>;
  summary: { count: number; stock_value?: number; low: number };
  categories: string[];
  warehouses: WarehouseOption[];
}

export interface MaterialShow {
  material: MaterialRow;
  stocks: Array<{ warehouse_id: number; name: string; stock: number }>;
  warehouses: WarehouseOption[];
  movements: Paginated<MaterialMovementRow>;
}

export interface MaterialFormData {
  material: MaterialRow | null;
  code: string;
  units: OptionRow[];
  categories: string[];
}

export interface MaterialAdjustmentRow {
  id: number;
  code: string;
  date: string;
  reason: string;
  reason_label: string;
  note: string | null;
  warehouse?: { id: number; name: string } | null;
  to_warehouse?: { id: number; name: string } | null;
  items_count?: number;
  user?: UserRef | null;
  items?: Array<{ id: number; material_id: number; direction: "in" | "out"; quantity: number; unit_cost?: number | null; note: string | null; material?: { id: number; code: string; name: string; unit: string } }>;
}

export interface MaterialOption {
  id: number;
  code: string;
  name: string;
  unit: string;
  stock?: number;
  /** Saldo di gudang dokumen (produksi). */
  available?: number;
  cost?: number;
}

export type OptionRowList = OptionRow[];

export interface SupplierRef {
  id: number;
  code: string;
  name: string;
}

export interface PurchaseOrderItemRow {
  id: number;
  item_type: "material" | "product";
  material_id: number | null;
  product_id: number | null;
  unit: string;
  quantity: number;
  received_quantity: number;
  billed_quantity: number;
  unit_price?: number;
  amount?: number;
  note: string | null;
  item_name: string | null;
  remaining_quantity: number;
  unbilled_quantity: number;
}

export interface PurchaseOrderRow {
  id: number;
  code: string;
  date: string;
  expected_date: string | null;
  status: string;
  status_label: string;
  reference: string | null;
  note: string | null;
  total?: number;
  supplier_id: number;
  warehouse_id?: number | null;
  warehouse?: { id: number; name: string } | null;
  supplier?: SupplierRef & { phone?: string | null; address?: string | null };
  items_count?: number;
  items?: PurchaseOrderItemRow[];
  can_receive: boolean;
  can_bill: boolean;
  /** auto_restock = draf dari Restock Otomatis. */
  origin?: string | null;
  user?: UserRef | null;
  ordered_at?: string | null;
  receipts?: Array<{ id: number; code: string; date: string; delivery_note: string | null; total?: number; user?: UserRef | null; warehouse?: { id: number; name: string } | null; inbound?: { id: number; code: string } | null; items: Array<{ id: number; purchase_order_item_id: number; quantity: number }> }>;
  bills?: PurchaseBillRow[];
}

export interface PurchaseBillRow {
  id: number;
  code: string;
  invoice_number: string | null;
  date: string;
  due_date: string | null;
  status: string;
  status_label: string;
  subtotal?: number;
  shipping_cost?: number;
  tax?: number;
  discount?: number;
  total?: number;
  paid_amount?: number;
  outstanding?: number;
  is_overdue: boolean;
  note: string | null;
  supplier?: SupplierRef;
  order?: { id: number; code: string } | null;
  items?: Array<{ id: number; description: string; quantity: number; unit_price?: number; amount?: number }>;
  payments?: Array<{ id: number; date: string; amount?: number; method: string; method_label: string; reference: string | null; note: string | null; voided_at: string | null; user?: UserRef | null }>;
}

export interface ProductRef {
  id: number;
  sku: string;
  name: string;
  unit?: string | null;
  cost?: number;
  stock?: number;
}

export interface BomItemRow {
  id: number;
  material_id: number;
  quantity: number;
  material?: MaterialOption | null;
}

export interface BomRow {
  id: number;
  product_id: number;
  output_quantity: number;
  extra_cost?: number;
  note: string | null;
  standard_cost?: number | null;
  items_count?: number;
  product?: ProductRef | null;
  items?: BomItemRow[];
}

export interface BomFormData {
  bom: BomRow | null;
  products: ProductRef[];
  materials: MaterialOption[];
  selected?: number | null;
}

export interface ProductionOutputRow {
  id: number;
  product_id: number;
  planned_quantity: number;
  good_quantity: number;
  reject_quantity: number;
  unit_cost?: number;
  total_cost?: number;
  product?: ProductRef | null;
}

export interface ProductionMaterialRow {
  id: number;
  material_id: number;
  planned_quantity: number;
  issued_quantity: number;
  returned_quantity: number;
  scrap_quantity: number;
  issued_cost?: number;
  returned_cost?: number;
  consumed_quantity: number;
  consumed_cost?: number;
  variance_quantity: number;
  material?: MaterialOption | null;
}

export interface ProductionOrderRow {
  id: number;
  code: string;
  date: string;
  target_date: string | null;
  status: string;
  status_label: string;
  note: string | null;
  extra_cost?: number;
  material_cost?: number;
  total_cost?: number;
  started_at: string | null;
  completed_date: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  wip_value?: number | null;
  is_late: boolean;
  /** auto_plan = draf dari Perencanaan Produksi. */
  origin?: string | null;
  warehouse_id?: number | null;
  warehouse?: { id: number; name: string } | null;
  outputs?: ProductionOutputRow[];
  materials?: ProductionMaterialRow[];
  user?: UserRef | null;
}

export interface ProductionFormData {
  order: ProductionOrderRow | null;
  code: string;
  products: ProductRef[];
  materials: MaterialOption[];
  boms: Array<{ id: number; product_id: number; output_quantity: number; extra_cost?: number; items: Array<{ id: number; material_id: number; quantity: number }> }>;
  warehouses: WarehouseOption[];
  /** material_id => warehouse_id => saldo */
  warehouse_stocks: Record<string, Record<string, number>>;
}

export interface AccountBalanceRow {
  id: number;
  code: string;
  name: string;
  type: "asset" | "liability" | "equity" | "revenue" | "expense";
  system_key: string | null;
  is_active: boolean;
  description?: string | null;
  debit: number;
  credit: number;
  balance: number;
  debit_balance?: number;
  credit_balance?: number;
}

export interface JournalLineRow {
  id: number;
  account_id: number;
  debit: number;
  credit: number;
  memo: string | null;
  account?: { id: number; code: string; name: string; type?: string } | null;
}

export interface JournalRow {
  id: number;
  code: string;
  date: string;
  description: string;
  is_manual: boolean;
  total: number;
  voided_at: string | null;
  source_label: string | null;
  source_url: string | null;
  purpose: string;
  lines?: JournalLineRow[];
  user?: UserRef | null;
}
