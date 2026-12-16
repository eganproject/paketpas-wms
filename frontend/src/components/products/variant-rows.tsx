"use client";

import { useEffect, useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import type { ValidationErrors } from "@/lib/types";

export interface VariantRow {
  uid: number;
  option1: string;
  option2: string;
  sku: string;
  barcode: string;
  location: string;
  min_stock: string | number;
  cost: string;
  image: File | null;
}

let uid = 0;
export function variantRow(row: Partial<VariantRow> = {}): VariantRow {
  return { uid: ++uid, option1: "", option2: "", sku: "", barcode: "", location: "", min_stock: 0, cost: "", image: null, ...row };
}

/** Pecah "Merah, Biru; Hitam" tanpa duplikat (abaikan besar-kecil huruf). */
export function splitValues(text: string): string[] {
  const seen = new Set<string>();
  return text
    .split(/[,;\n]/)
    .map((value) => value.trim())
    .filter((value) => {
      const key = value.toLowerCase();
      if (value === "" || seen.has(key)) return false;
      seen.add(key);
      return true;
    });
}

/** Potongan SKU: huruf/angka saja, huruf besar, maksimal 12 karakter. */
export function skuCode(value: string): string {
  return value
    .normalize("NFKD")
    .replace(/[^A-Za-z0-9]+/g, "")
    .toUpperCase()
    .slice(0, 12);
}

/**
 * Susun ulang baris dari kombinasi nilai atribut. Baris yang kombinasinya
 * sudah ada dipertahankan (berikut isian dan gambarnya).
 */
export function generateVariants(rows: VariantRow[], values1: string, values2: string, hasSecond: boolean, prefix: string): VariantRow[] | null {
  const first = splitValues(values1);
  const second: Array<string | null> = hasSecond ? splitValues(values2) : [null];
  if (!first.length || !second.length) return null;
  const key = (o1: string, o2: string | null) => `${o1}`.trim().toLowerCase() + "|" + (hasSecond ? `${o2 ?? ""}`.trim().toLowerCase() : "");
  const kept = new Map(rows.map((row) => [key(row.option1, row.option2), row]));
  const code = skuCode(prefix);
  return first.flatMap((option1) =>
    second.map((option2) => {
      const existing = kept.get(key(option1, option2));
      if (existing) return existing;
      const parts = [code, skuCode(option1), option2 ? skuCode(option2) : null].filter(Boolean);
      return variantRow({ option1, option2: option2 ?? "", sku: parts.join("-") });
    }),
  );
}

function RowImage({ file, onChange, label }: { file: File | null; onChange: (file: File | null) => void; label: string }) {
  const [url, setUrl] = useState<string | null>(null);
  useEffect(() => {
    if (!file) {
      setUrl(null);
      return;
    }
    const next = URL.createObjectURL(file);
    setUrl(next);
    return () => URL.revokeObjectURL(next);
  }, [file]);
  return (
    <label className="relative flex size-10 cursor-pointer items-center justify-center overflow-hidden rounded-lg bg-stone-50 text-stone-300 ring-1 ring-line ring-inset hover:ring-stone-300 focus-within:ring-2 focus-within:ring-brand-500" title="Pilih gambar varian">
      {url ? <img src={url} alt="" className="size-full object-cover" /> : <Icons.camera className="size-4" aria-hidden="true" />}
      <input type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" aria-label={label} onChange={(e) => onChange(e.target.files?.[0] ?? null)} />
    </label>
  );
}

/** Pesan galat baris varian (variants.*), tanpa duplikat. */
export function variantErrors(errors: ValidationErrors): string[] {
  return Array.from(new Set(Object.entries(errors).filter(([key]) => key.startsWith("variants.")).flatMap(([, messages]) => messages)));
}

/** Tabel isian varian: gambar, atribut, SKU, barcode, lokasi, stok minimum, HPP. */
export function VariantRowsTable({
  rows,
  onChange,
  option1Label,
  option2Label,
  showCost,
  emptyText,
}: {
  rows: VariantRow[];
  onChange: (rows: VariantRow[]) => void;
  option1Label: string;
  option2Label: string | null;
  showCost: boolean;
  emptyText?: string;
}) {
  const setRow = (index: number, changes: Partial<VariantRow>) => onChange(rows.map((row, i) => (i === index ? { ...row, ...changes } : row)));
  const hasSecond = option2Label !== null;
  const columns = 7 + (hasSecond ? 1 : 0) + (showCost ? 1 : 0);

  return (
    <div className="-mx-4 overflow-x-auto sm:mx-0">
      <table className="w-full min-w-[46rem] text-sm">
        <caption className="sr-only">Daftar varian</caption>
        <thead>
          <tr className="border-b border-line text-left text-xs text-stone-500">
            <th scope="col" className="w-14 px-2 py-2 font-medium">Gambar</th>
            <th scope="col" className="px-2 py-2 font-medium">{option1Label || "Atribut 1"}</th>
            {hasSecond ? <th scope="col" className="px-2 py-2 font-medium">{option2Label}</th> : null}
            <th scope="col" className="px-2 py-2 font-medium">SKU</th>
            <th scope="col" className="px-2 py-2 font-medium">Barcode</th>
            <th scope="col" className="px-2 py-2 font-medium">Lokasi Rak</th>
            <th scope="col" className="w-24 px-2 py-2 font-medium">Stok Min.</th>
            {showCost ? (
              <th scope="col" className="w-28 px-2 py-2 font-medium" title="Harga pokok per satuan untuk varian ini, dalam rupiah. Opsional; dipakai Ringkasan Bisnis untuk laba dan nilai stok.">
                HPP
              </th>
            ) : null}
            <th scope="col" className="w-10 px-2 py-2">
              <span className="sr-only">Aksi</span>
            </th>
          </tr>
        </thead>
        <tbody className="divide-y divide-line">
          {rows.map((row, index) => {
            const n = index + 1;
            return (
              <tr key={row.uid}>
                <td className="px-2 py-2">
                  <RowImage file={row.image} onChange={(image) => setRow(index, { image })} label={`Gambar varian baris ${n}`} />
                </td>
                <td className="px-2 py-2">
                  <Input aria-label={`${option1Label || "Atribut 1"} baris ${n}`} value={row.option1} onChange={(e) => setRow(index, { option1: e.target.value })} required className="min-w-24" />
                </td>
                {hasSecond ? (
                  <td className="px-2 py-2">
                    <Input aria-label={`${option2Label} baris ${n}`} value={row.option2} onChange={(e) => setRow(index, { option2: e.target.value })} required className="min-w-24" />
                  </td>
                ) : null}
                <td className="px-2 py-2">
                  <Input aria-label={`SKU baris ${n}`} value={row.sku} onChange={(e) => setRow(index, { sku: e.target.value })} required className="min-w-40 font-mono uppercase" />
                </td>
                <td className="px-2 py-2">
                  <Input aria-label={`Barcode baris ${n}`} value={row.barcode} onChange={(e) => setRow(index, { barcode: e.target.value })} className="min-w-32 font-mono" />
                </td>
                <td className="px-2 py-2">
                  <Input aria-label={`Lokasi rak baris ${n}`} value={row.location} onChange={(e) => setRow(index, { location: e.target.value })} className="min-w-24 font-mono" />
                </td>
                <td className="px-2 py-2">
                  <Input aria-label={`Stok minimum baris ${n}`} type="number" min={0} inputMode="numeric" value={row.min_stock} onChange={(e) => setRow(index, { min_stock: e.target.value })} className="min-w-18" />
                </td>
                {showCost ? (
                  <td className="px-2 py-2">
                    <Input aria-label={`HPP baris ${n}`} type="number" min={0} step={1} inputMode="numeric" placeholder="opsional" value={row.cost} onChange={(e) => setRow(index, { cost: e.target.value })} className="min-w-24" />
                  </td>
                ) : null}
                <td className="px-2 py-2">
                  <Button type="button" variant="ghost" size="icon-sm" aria-label={`Hapus baris ${n}`} title="Hapus baris" onClick={() => onChange(rows.filter((_, i) => i !== index))} className="text-stone-400 hover:text-red-600">
                    <Icons.trash />
                  </Button>
                </td>
              </tr>
            );
          })}
          {!rows.length ? (
            <tr>
              <td colSpan={columns} className="py-6 text-center text-sm text-stone-500">
                {emptyText ?? "Isi nilai atribut lalu klik Buat Kombinasi, atau tambah baris manual."}
              </td>
            </tr>
          ) : null}
        </tbody>
      </table>
    </div>
  );
}

/** Baris varian → bentuk kiriman Laravel (variants[i][...]); HPP hanya bila boleh. */
export function variantPayload(rows: VariantRow[], hasSecond: boolean, showCost: boolean) {
  return rows.map((row) => ({
    option1: row.option1,
    ...(hasSecond ? { option2: row.option2 } : {}),
    sku: row.sku,
    barcode: row.barcode,
    location: row.location,
    min_stock: row.min_stock,
    ...(showCost ? { cost: row.cost } : {}),
    ...(row.image ? { image: row.image } : {}),
  }));
}
