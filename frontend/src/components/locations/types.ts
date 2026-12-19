import type { WarehouseOption, WarehouseRef } from "@/components/domain/warehouse";
import type { PersonRef } from "@/components/inbounds/types";
import type { Paginated } from "@/lib/types";

/** Lokasi aktif dari WarehouseLocation::options(). */
export interface LocationOption {
  id: number;
  warehouse_id: number;
  code: string;
  zone: string | null;
  name: string | null;
  type: string;
  type_label?: string;
}

/** Kapasitas rak terisi (App\Locations\LocationCapacity::describe). */
export interface LocationCapacityInfo {
  max_cbm: number | null;
  max_weight_kg: number | null;
  cbm: number;
  weight_kg: number;
  percent: number | null;
  incomplete: number;
  state: "unlimited" | "ok" | "nearly_full" | "over";
}

export interface LocationRow extends LocationOption {
  pick_sequence: number;
  max_cbm?: number | null;
  max_weight_kg?: number | null;
  capacity?: LocationCapacityInfo;
  is_active: boolean;
  units: number;
  damaged_units: number;
  sku_count: number;
  warehouse?: (WarehouseRef & { code?: string }) | null;
}

export interface LocationsIndex {
  locations: Paginated<LocationRow>;
  warehouses: WarehouseOption[];
  zones: string[];
  types: Record<string, string>;
  stats: { locations: number; active: number; filled: number; unplaced_units: number; unplaced_skus: number; nearly_full?: number };
  layouts: Array<{ key: string; label: string }>;
}

export interface LocationProduct {
  id: number;
  sku: string;
  name: string;
  unit: string;
  image_url?: string | null;
}

export interface LocationContent {
  id: number;
  product_id: number;
  stock: number;
  damaged_stock: number;
  product: LocationProduct | null;
}

export interface LocationMovementRow {
  id: number;
  product_id: number;
  bucket: "good" | "damaged" | string;
  quantity: number;
  balance_after: number;
  description: string | null;
  created_at: string | null;
  reference_code?: string | null;
  reference_url?: string | null;
  product?: LocationProduct | null;
  user?: PersonRef | null;
}

export interface LocationShow {
  location: LocationRow;
  contents: Paginated<LocationContent>;
  movements: LocationMovementRow[];
  totals: { units: number; damaged: number; skus: number };
  capacity?: LocationCapacityInfo;
  types: Record<string, string>;
  warehouses: WarehouseOption[];
}

export interface PutawayRow {
  key: string;
  warehouse_id: number;
  product_id: number;
  sku: string;
  name: string;
  unit: string;
  unplaced: number;
  unplaced_damaged: number;
  suggested_location_id: number | null;
  suggested_location_code: string | null;
}

export interface LocationMoveRow {
  id: number;
  code: string;
  date: string;
  kind: "putaway" | "move" | string;
  kind_label: string;
  note: string | null;
  warehouse_id: number;
  warehouse?: WarehouseRef | null;
  user?: PersonRef | null;
  items_count?: number;
  items_sum_quantity?: number | string | null;
  created_at?: string | null;
}

export interface LocationMoveItem {
  id: number;
  product_id: number;
  from_location_id: number | null;
  to_location_id: number | null;
  bucket: string;
  quantity: number;
  product: LocationProduct | null;
  from_location: { id: number; code: string } | null;
  to_location: { id: number; code: string } | null;
}

export interface LocationMovesIndex {
  tab: "antrean" | "riwayat";
  warehouses: WarehouseOption[];
  locations: LocationOption[];
  queue_count: number;
  queue: Paginated<PutawayRow> | null;
  moves: Paginated<LocationMoveRow> | null;
}

export interface LocationMoveForm {
  code: string;
  warehouse_id: number;
  warehouses: WarehouseOption[];
  locations: LocationOption[];
  products: LocationProduct[];
  lines: Array<{ product_id: number; from_location_id: number | null; to_location_id: number | null; bucket: string; quantity: number }>;
}

export interface ProductLocationStock {
  product_id: number;
  warehouse_id: number;
  stock: number;
  damaged_stock: number;
  unplaced: number;
  unplaced_damaged: number;
  locations: Array<{ id: number; code: string; stock: number; damaged_stock: number }>;
  suggested_location_id: number | null;
}

/** Pilihan lokasi untuk Select, disaring per gudang. */
export function locationOptions(locations: LocationOption[] | null | undefined, warehouseId?: string | number | null) {
  return (locations ?? [])
    .filter((l) => !warehouseId || String(l.warehouse_id) === String(warehouseId))
    .map((l) => ({ value: String(l.id), label: l.zone && !l.code.startsWith(l.zone) ? `${l.code} · ${l.zone}` : l.code }));
}

/** Saran lokasi ambil dari LocationLedger::suggest. */
export interface PickSuggestion {
  locations: Array<{ id: number; code: string; quantity: number }>;
  unplaced: number;
  short: number;
  label?: string;
}
