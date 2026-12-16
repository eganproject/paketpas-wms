"use client";

import type { ReactNode } from "react";
import { Sku } from "@/components/domain/product";
import { formatDecimal } from "@/components/reports/report-kit";
import { Card } from "@/components/ui/card";
import type { SortState } from "@/components/ui/data-table";
import { formatNumber, formatRupiah } from "@/lib/format";
import type { Paginated } from "@/lib/types";

export interface OwnerProduct {
  id: number;
  sku: string;
  name: string;
  stock: number;
  is_bundle?: boolean;
}

export interface TabProps<T> {
  data: T;
  range: { from: string | null; to: string | null };
  get: (key: string) => string;
  update: (changes: Record<string, string | number | null | undefined>, options?: { resetPage?: boolean; replace?: boolean }) => void;
  openProduct: (id: number) => void;
}

export type { Paginated };

export const n = (value: unknown) => formatNumber(value);
/** Kunci yang tidak terkirim (data sensitif tanpa izin) tampil "—", bukan Rp 0. */
export const rp = (value: unknown) => (value === undefined ? "—" : formatRupiah(Number(value ?? 0)));
export const pct = (value: number | null | undefined) => (value === null || value === undefined ? "—" : `${formatDecimal(value, 1)}%`);

/** "2 hari 3 jam" / "5 jam" — sama dengan $hours di Blade. */
export function hours(h: number): string {
  if (h >= 24) {
    const rest = h % 24;
    return `${Math.floor(h / 24)} hari ${rest ? `${rest} jam` : ""}`.trim();
  }
  return `${h} jam`;
}

/** Kartu tabel dengan judul dan keterangan opsional. */
export function TableCard({ title, description, children, className }: { title: ReactNode; description?: ReactNode; children: ReactNode; className?: string }) {
  return (
    <Card className={["overflow-hidden", className].filter(Boolean).join(" ")}>
      <div className="border-b border-line px-4 py-3">
        <h2 className="text-sm font-medium text-ink">{title}</h2>
        {description ? <p className="text-xs text-stone-500">{description}</p> : null}
      </div>
      {children}
    </Card>
  );
}

/** Nama barang (membuka kartu stok di panel samping) + SKU. */
export function ProductCell({ product, onOpen, extra }: { product: OwnerProduct | null | undefined; onOpen: (id: number) => void; extra?: ReactNode }) {
  if (!product) return <span className="text-stone-400">Barang sudah dihapus</span>;
  return (
    <div className="min-w-0">
      <button
        type="button"
        onClick={(e) => {
          e.stopPropagation();
          onOpen(product.id);
        }}
        className="max-w-full truncate text-left font-medium text-ink underline-offset-4 hover:underline"
      >
        {product.name}
      </button>
      <p className="mt-0.5 flex flex-wrap items-center gap-1 text-xs text-stone-500">
        <Sku value={product.sku} />
        {extra}
      </p>
    </div>
  );
}

/**
 * Urutan kolom pada daftar yang diurutkan Listing::collection. Kolom angka
 * mulai dari terbesar; klik lagi membalik arah.
 */
export function sortProps(get: TabProps<unknown>["get"], update: TabProps<unknown>["update"], pageName: string, fallback: SortState, ascFirst: string[] = []) {
  const sortKey = pageName === "page" ? "sort" : `${pageName}_sort`;
  const dirKey = pageName === "page" ? "dir" : `${pageName}_dir`;
  const current: SortState = get(sortKey) ? { key: get(sortKey), direction: get(dirKey) === "asc" ? "asc" : "desc" } : fallback;
  return {
    sort: current,
    onSortChange: (next: SortState) => {
      const direction = current.key === next.key ? (current.direction === "asc" ? "desc" : "asc") : ascFirst.includes(next.key) ? "asc" : "desc";
      update({ [sortKey]: next.key, [dirKey]: direction, [pageName]: null }, { resetPage: false });
    },
  };
}

/** Bar horizontal tipis untuk perbandingan dalam satu kolom. */
export function MiniBar({ value, max, className = "bg-brand-500", label }: { value: number; max: number; className?: string; label?: string }) {
  const width = max > 0 ? Math.round((value / max) * 100) : 0;
  return (
    <div className="h-1.5 w-full overflow-hidden rounded-full bg-stone-100" role={label ? "img" : undefined} aria-label={label} aria-hidden={label ? undefined : true}>
      <div className={["h-full rounded-full", className].join(" ")} style={{ width: `${width}%` }} />
    </div>
  );
}
