"use client";

import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/feedback";
import { Input, Select } from "@/components/ui/input";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

export interface CatalogItem {
  id: number;
  sku: string;
  name: string;
  unit: string;
  stock: number;
}

export interface RecipeRow {
  key: string;
  component_id: string;
  quantity: number | string;
}

let sequence = 0;
export function recipeRow(row: Partial<RecipeRow> = {}): RecipeRow {
  return { key: `component-${++sequence}`, component_id: String(row.component_id ?? ""), quantity: row.quantity ?? 1 };
}

/** Perhitungan isi paket — sama dengan resources/js/bundle-recipe.js. */
export function recipeStats(rows: RecipeRow[], catalog: CatalogItem[]) {
  const component = (row: RecipeRow) => catalog.find((item) => String(item.id) === String(row.component_id));
  const setsFrom = (row: RecipeRow) => {
    const item = component(row);
    const per = Number(row.quantity || 0);
    if (!item || per < 1) return null;
    return Math.floor(Number(item.stock || 0) / per);
  };
  const sets = rows.map(setsFrom).filter((value): value is number => value !== null);
  const availability = sets.length ? Math.min(...sets) : 0;
  const filledRows = rows.filter((row) => row.component_id).length;
  const totalUnits = rows.filter((row) => row.component_id).reduce((total, row) => total + Number(row.quantity || 0), 0);
  const isDuplicate = (row: RecipeRow) => Boolean(row.component_id) && rows.filter((other) => String(other.component_id) === String(row.component_id)).length > 1;
  const isBottleneck = (row: RecipeRow) => {
    const value = setsFrom(row);
    return value !== null && filledRows > 1 && value === availability;
  };
  return { component, setsFrom, availability, filledRows, totalUnits, isDuplicate, isBottleneck, hasDuplicate: rows.some(isDuplicate) };
}

/** Editor "Isi Paket": barang isi, jumlah per paket, dan berapa paket yang bisa dirakit. */
export function BundleEditor({
  rows,
  catalog,
  onChange,
  errors,
}: {
  rows: RecipeRow[];
  catalog: CatalogItem[];
  onChange: (rows: RecipeRow[]) => void;
  errors: (key: string) => string | undefined;
}) {
  const stats = recipeStats(rows, catalog);
  const setRow = (index: number, changes: Partial<RecipeRow>) => onChange(rows.map((row, i) => (i === index ? { ...row, ...changes } : row)));
  const remove = (index: number) => {
    const next = rows.filter((_, i) => i !== index);
    onChange(next.length ? next : [recipeRow()]);
  };
  const listError = errors("components");

  return (
    <Card className="overflow-hidden">
      <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3.5 sm:px-5">
        <div>
          <h2 className="text-sm font-semibold text-ink">Isi Paket</h2>
          <p className="mt-0.5 text-xs text-stone-500">
            {stats.filledRows} barang · <span className="font-medium text-ink">{stats.totalUnits}</span> unit per paket · bisa dirakit{" "}
            <span className="font-medium text-ink">{stats.availability}</span>
          </p>
        </div>
        <Button type="button" variant="secondary" size="sm" onClick={() => onChange([...rows, recipeRow()])} disabled={!catalog.length}>
          <Icons.plus /> Tambah Barang
        </Button>
      </div>
      {listError ? (
        <p role="alert" className="px-4 pt-3 text-xs font-medium text-red-600 sm:px-5">
          {listError}
        </p>
      ) : null}

      {!catalog.length ? (
        <EmptyState title="Belum ada barang yang bisa dijadikan isi" description="Paket hanya boleh berisi barang biasa. Tambahkan barangnya lebih dulu." />
      ) : (
        <>
          <ul className="divide-y divide-line">
            {rows.map((row, index) => {
              const item = stats.component(row);
              const sets = stats.setsFrom(row);
              const rowError = errors(`components.${index}.component_id`) ?? errors(`components.${index}.quantity`) ?? errors(`components.${index}`);
              return (
                <li key={row.key} className="px-4 py-4 sm:px-5">
                  <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                    <div className="flex-1 space-y-1.5">
                      <label htmlFor={`${row.key}-item`} className="block text-xs font-medium text-stone-500">
                        Barang #{index + 1}
                      </label>
                      <Select
                        id={`${row.key}-item`}
                        value={row.component_id}
                        onChange={(e) => setRow(index, { component_id: e.target.value })}
                        placeholder="Pilih barang…"
                        options={catalog.map((c) => ({ value: String(c.id), label: `${c.sku} — ${c.name}` }))}
                        aria-invalid={rowError || stats.isDuplicate(row) ? true : undefined}
                      />
                      {stats.isDuplicate(row) ? (
                        <p className="flex items-center gap-1.5 text-[11px] font-medium text-red-600">
                          <Icons.warning className="size-3.5 shrink-0" aria-hidden="true" />
                          Barang ini sudah ada di baris lain. Gabungkan jumlahnya menjadi satu baris.
                        </p>
                      ) : null}
                      {item ? (
                        <p className="flex flex-wrap items-center gap-1.5">
                          <Sku value={item.sku} />
                          <span className="text-[11px] text-stone-400">
                            Stok tersedia: {formatNumber(item.stock)} {item.unit}
                          </span>
                        </p>
                      ) : null}
                      {rowError ? (
                        <p role="alert" className="text-xs font-medium text-red-600">
                          {rowError}
                        </p>
                      ) : null}
                    </div>
                    <div className="grid grid-cols-[1fr_1fr_auto] items-end gap-3 sm:contents">
                      <div className="space-y-1.5 sm:w-32">
                        <label htmlFor={`${row.key}-qty`} className="block text-xs font-medium text-stone-500">
                          Per paket
                        </label>
                        <Input id={`${row.key}-qty`} type="number" min={1} inputMode="numeric" value={row.quantity} onChange={(e) => setRow(index, { quantity: e.target.value })} />
                      </div>
                      <div className="space-y-1.5 sm:w-32">
                        <p className="text-xs font-medium text-stone-500">Cukup untuk</p>
                        <p
                          className={cn(
                            "flex h-10 items-center justify-center rounded-lg text-sm font-semibold ring-1 ring-inset",
                            sets === null ? "bg-stone-50 text-stone-400 ring-line" : stats.isBottleneck(row) ? "bg-amber-50 text-amber-700 ring-amber-200" : "bg-stone-50 text-stone-600 ring-line",
                          )}
                        >
                          {sets === null ? "—" : `${sets} paket`}
                        </p>
                      </div>
                      <div className="sm:pt-6">
                        <Button type="button" variant="ghost" size="icon" aria-label={`Hapus baris ${index + 1}`} title="Hapus baris" onClick={() => remove(index)} className="text-stone-400 hover:text-red-600">
                          <Icons.trash />
                        </Button>
                      </div>
                    </div>
                  </div>
                </li>
              );
            })}
          </ul>
          {stats.filledRows > 1 ? (
            <div className="flex items-start gap-2.5 border-t border-line bg-stone-50/60 px-4 py-3.5 text-xs text-stone-600 sm:px-5">
              <Icons.info className="mt-0.5 size-4 shrink-0 text-stone-300" aria-hidden="true" />
              <span>
                Paket ini bisa dirakit sebanyak <span className="font-semibold text-ink">{stats.availability}</span> kali — dibatasi oleh barang yang bertanda kuning. Menambah stok barang lain
                tidak menaikkan angka itu.
              </span>
            </div>
          ) : null}
          {stats.hasDuplicate ? (
            <div className="flex items-start gap-2.5 border-t border-red-100 bg-red-50 px-4 py-3.5 text-sm text-red-700 sm:px-5" role="alert">
              <Icons.warning className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
              <span>Ada barang yang disebut lebih dari sekali. Jumlah per paket harus satu angka, jadi gabungkan barisnya.</span>
            </div>
          ) : null}
        </>
      )}
    </Card>
  );
}
