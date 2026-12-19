"use client";

import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { cn } from "@/lib/utils";

/** Barang seperti dikirim Laravel (model Product + frontendAttributes). */
export interface ProductRow {
  id: number;
  sku: string;
  barcode: string | null;
  name: string;
  category: string | null;
  unit: string;
  /** Isi satu koli (satuan dasar); null bila tidak diterima per koli. */
  units_per_carton?: number | null;
  /** Berat (gram) & ukuran (cm) per satuan dan per koli (docs/BERAT-DIMENSI.md). */
  weight_grams?: number | null;
  length_cm?: number | null;
  width_cm?: number | null;
  height_cm?: number | null;
  carton_weight_grams?: number | null;
  carton_length_cm?: number | null;
  carton_width_cm?: number | null;
  carton_height_cm?: number | null;
  location: string | null;
  stock: number;
  damaged_stock?: number;
  min_stock: number;
  is_active: boolean;
  type: "single" | "bundle" | string;
  product_group_id: number | null;
  option1?: string | null;
  option2?: string | null;
  cost?: number | string | null;
  is_bundle: boolean;
  is_variant: boolean;
  variant_label: string;
  image_url: string | null;
  available_stock: number | null;
  stock_status: "aman" | "menipis" | "habis" | null;
  group?: { id: number; name: string; variants_count?: number; image_url?: string | null } | null;
}

const SIZES = {
  xs: "size-8 rounded-md",
  sm: "size-10 rounded-lg",
  md: "size-12 rounded-lg",
  lg: "size-16 rounded-xl",
} as const;

/** Gambar kecil barang; kotak abu-abu dengan ikon bila belum ada gambar. */
export function ProductThumb({ url, name, size = "sm", className }: { url: string | null | undefined; name: string; size?: keyof typeof SIZES; className?: string }) {
  if (!url) {
    return (
      <span className={cn("inline-flex shrink-0 items-center justify-center bg-stone-100 text-stone-400 ring-1 ring-line ring-inset", SIZES[size], className)} title="Belum ada gambar">
        <Icons.package className="size-1/2" aria-hidden="true" />
      </span>
    );
  }
  return <img src={url} alt={name} loading="lazy" className={cn("shrink-0 bg-stone-100 object-cover ring-1 ring-line ring-inset", SIZES[size], className)} />;
}

export function Sku({ value, className }: { value: string; className?: string }) {
  return <span className={cn("rounded bg-stone-100 px-1.5 py-0.5 font-mono text-[11px] text-stone-600", className)}>{value}</span>;
}

const STATUS = {
  aman: { tone: "success", label: "Aman" },
  menipis: { tone: "warning", label: "Menipis" },
  habis: { tone: "danger", label: "Habis" },
} as const;

export function StockStatusBadge({ status }: { status: ProductRow["stock_status"] }) {
  if (!status) return null;
  const config = STATUS[status] ?? STATUS.aman;
  return (
    <Badge tone={config.tone} dot>
      {config.label}
    </Badge>
  );
}
