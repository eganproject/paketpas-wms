"use client";

import { useRouter } from "next/navigation";
import type { ReactNode } from "react";
import { ProductDetail } from "@/components/products/product-detail";
import type { BadgeTone } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Sheet } from "@/components/ui/sheet";
import { linkHref } from "@/lib/routes";
import { cn } from "@/lib/utils";

export interface BadgeData {
  label: string;
  variant: string;
}

/** Varian badge Blade (success, warning, danger, outline, neutral, ...) ke nada Badge React. */
export function badgeTone(variant: string | null | undefined): BadgeTone {
  switch (variant) {
    case "success":
    case "warning":
    case "danger":
    case "info":
    case "brand":
    case "dark":
    case "purple":
      return variant;
    default:
      return "neutral";
  }
}

const decimalFormats = new Map<number, Intl.NumberFormat>();

/** Angka dengan jumlah desimal tetap, gaya Indonesia (1.234,50) — setara number_format(x, d, ',', '.'). */
export function formatDecimal(value: unknown, digits = 1): string {
  const n = typeof value === "number" ? value : Number(value ?? 0);
  if (!decimalFormats.has(digits)) {
    decimalFormats.set(digits, new Intl.NumberFormat("id-ID", { minimumFractionDigits: digits, maximumFractionDigits: digits }));
  }
  return decimalFormats.get(digits)!.format(Number.isFinite(n) ? n : 0);
}

/** Dua kotak tanggal "dari" dan "sampai" untuk saringan periode laporan. */
export function DateRangeInputs({
  from,
  to,
  onChange,
  className,
  label = "Periode",
}: {
  from: string;
  to: string;
  onChange: (changes: { from?: string | null; to?: string | null }) => void;
  className?: string;
  label?: string;
}) {
  return (
    <fieldset className={cn("grid grid-cols-2 gap-2 sm:flex sm:items-center", className)}>
      <legend className="sr-only">{label}</legend>
      <Input type="date" aria-label="Dari tanggal" title="Dari tanggal" value={from} onChange={(e) => onChange({ from: e.target.value || null })} className="sm:w-40" />
      <Input type="date" aria-label="Sampai tanggal" title="Sampai tanggal" value={to} onChange={(e) => onChange({ to: e.target.value || null })} className="sm:w-40" />
    </fieldset>
  );
}

/** Panel samping kartu stok barang, dipakai laporan dan mutasi stok. */
export function ProductSheet({ id, onClose, title, breadcrumb }: { id: string | null; onClose: () => void; title?: ReactNode; breadcrumb?: ReactNode }) {
  const router = useRouter();
  return (
    <Sheet
      open={id !== null}
      onOpenChange={(value) => (!value ? onClose() : undefined)}
      title={title ?? "Kartu stok"}
      breadcrumb={breadcrumb}
      onExpand={id ? () => router.push(linkHref(`/admin/products/${id}`)) : undefined}
    >
      {id ? <ProductDetail id={id} /> : null}
    </Sheet>
  );
}

/** Pil kecil berisi keterangan periode dan angka pendukung di bawah kartu ringkasan. */
export function InfoPill({ children, tone = "neutral" }: { children: ReactNode; tone?: "neutral" | "success" | "danger" | "info" }) {
  return (
    <span
      className={cn(
        "inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs",
        {
          neutral: "bg-white text-stone-600 ring-1 ring-line ring-inset",
          success: "bg-emerald-50 font-medium text-emerald-700",
          danger: "bg-red-50 font-medium text-red-700",
          info: "bg-sky-50 font-medium text-sky-700",
        }[tone],
      )}
    >
      {children}
    </span>
  );
}
