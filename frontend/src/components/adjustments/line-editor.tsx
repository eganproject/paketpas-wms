"use client";

/**
 * Editor baris barang (partials/line-items Blade) untuk dua jenis dokumen:
 *  - adjustment: Tercatat (dari saldo yang dikoreksi), Hitung Fisik, Selisih;
 *  - return: Jumlah, Rusak, Hilang, sisanya layak jual.
 */

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/feedback";
import { DateInput, Input } from "@/components/ui/input";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import { ProductPicker } from "./product-picker";
import { signed } from "./shared";

export interface LineProduct {
  id: number;
  sku: string;
  name: string;
  unit: string;
  barcode?: string | null;
  stock: number;
  damaged_stock?: number | null;
  available_stock?: number | null;
  is_bundle?: boolean;
}

export interface LineRow {
  key: number;
  product_id: number | null;
  quantity: number | "";
  damaged: number | "";
  missing: number | "";
  actual: number | "";
  note: string;
  /** Retur (modul Batch & Kedaluwarsa): kosong = kembali ke batch pengirimannya. */
  lot_code?: string;
  expiry_date?: string;
}

let sequence = 0;

export function blankRow(): LineRow {
  sequence += 1;
  return { key: sequence, product_id: null, quantity: 1, damaged: 0, missing: 0, actual: 0, note: "" };
}

export function makeRow(values: Partial<Omit<LineRow, "key">>): LineRow {
  return { ...blankRow(), ...values };
}

const num = (v: number | "" | null | undefined) => Number(v || 0);

function systemOf(product: LineProduct | undefined, bucket: string): number {
  if (!product) return 0;
  return bucket === "damaged" ? Number(product.damaged_stock ?? 0) : Number(product.stock ?? 0);
}

export function lineTotals(rows: LineRow[], products: LineProduct[], bucket = "good") {
  const filled = rows.filter((r) => r.product_id);
  const byId = new Map(products.map((p) => [p.id, p]));
  const diff = (r: LineRow) => num(r.actual) - systemOf(byId.get(r.product_id as number), bucket);
  const good = (r: LineRow) => Math.max(0, num(r.quantity) - num(r.damaged) - num(r.missing));
  return {
    filled: filled.length,
    total: filled.reduce((t, r) => t + num(r.quantity), 0),
    changed: filled.filter((r) => diff(r) !== 0).length,
    increase: filled.reduce((t, r) => t + Math.max(0, diff(r)), 0),
    decrease: filled.reduce((t, r) => t + Math.max(0, -diff(r)), 0),
    good: filled.reduce((t, r) => t + good(r), 0),
    damaged: filled.reduce((t, r) => t + num(r.damaged), 0),
    missing: filled.reduce((t, r) => t + num(r.missing), 0),
  };
}

export function LineEditor({
  mode,
  products,
  rows,
  onChange,
  bucket = "good",
  error,
  errorKeys,
  withLots = false,
}: {
  mode: "adjustment" | "return";
  /** Kolom batch & kedaluwarsa opsional (retur, modul Batch & Kedaluwarsa). */
  withLots?: boolean;
  products: LineProduct[];
  rows: LineRow[];
  onChange: (rows: LineRow[]) => void;
  bucket?: string;
  /** Galat validasi Laravel, kunci "items" atau "items.N.field" (N = urutan baris terisi). */
  error: (key: string) => string | undefined;
  /** Kunci galat yang ada (Object.keys(errors)), supaya galat "items" tidak tertukar dengan "items.N.*". */
  errorKeys?: string[];
}) {
  const byId = new Map(products.map((p) => [p.id, p]));
  const totals = lineTotals(rows, products, bucket);
  const adjustment = mode === "adjustment";

  const patch = (key: number, changes: Partial<LineRow>) => onChange(rows.map((r) => (r.key === key ? { ...r, ...changes } : r)));
  const remove = (key: number) => {
    const next = rows.filter((r) => r.key !== key);
    onChange(next.length ? next : [blankRow()]);
  };
  const add = () => onChange([...rows, blankRow()]);
  const isDuplicate = (row: LineRow) => row.product_id !== null && rows.filter((r) => r.product_id === row.product_id).length > 1;

  // Laravel menomori baris setelah baris kosong dibuang.
  const filledIndexes = new Map<number, number>();
  rows.filter((r) => r.product_id).forEach((r, i) => filledIndexes.set(r.key, i));
  const listError = errorKeys?.includes("items") ? error("items") : undefined;

  return (
    <section className="rounded-[var(--radius-card)] border border-line bg-white" aria-labelledby="line-editor-title">
      <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3 sm:px-5">
        <div>
          <h2 id="line-editor-title" className="text-[15px] font-semibold text-ink">
            Baris Barang
          </h2>
          <p className="mt-0.5 text-xs text-stone-500" aria-live="polite">
            {totals.filled} baris · total <span className="font-medium text-ink">{formatNumber(totals.total)}</span> unit
            {adjustment ? (
              <>
                {" "}
                · <span className="font-medium text-ink">{totals.changed}</span> baris berselisih · <span className="font-medium text-emerald-600">+{formatNumber(totals.increase)}</span> ·{" "}
                <span className="font-medium text-red-600">-{formatNumber(totals.decrease)}</span>
              </>
            ) : (
              <>
                {" "}
                · <span className="font-medium text-emerald-600">{formatNumber(totals.good)}</span> layak jual ·{" "}
                <span className="font-medium text-red-600">{formatNumber(totals.damaged)}</span> rusak · <span className="font-medium text-amber-600">{formatNumber(totals.missing)}</span> hilang
              </>
            )}
          </p>
        </div>
        <Button type="button" variant="secondary" size="sm" onClick={add} disabled={products.length === 0}>
          <Icons.plus /> Tambah Baris
        </Button>
      </div>

      {listError ? (
        <p role="alert" className="px-4 pt-3 text-xs font-medium text-red-600 sm:px-5">
          {listError}
        </p>
      ) : null}

      {products.length === 0 ? (
        <EmptyState
          title="Belum ada barang aktif"
          description="Tambahkan barang di menu Barang sebelum membuat dokumen."
          action={
            <Can ability="products.create">
              <Button asChild>
                <Link href="/products/create">
                  <Icons.plus /> Tambah Barang
                </Link>
              </Button>
            </Can>
          }
        />
      ) : (
        <ol className="divide-y divide-stone-100">
          {rows.map((row, index) => {
            const product = row.product_id ? byId.get(row.product_id) : undefined;
            const at = filledIndexes.get(row.key) ?? -1;
            const rowError = (field: string) => (at >= 0 ? error(`items.${at}.${field}`) : undefined);
            const system = systemOf(product, bucket);
            const difference = product ? num(row.actual) - system : 0;
            const good = Math.max(0, num(row.quantity) - num(row.damaged) - num(row.missing));
            const overChecked = num(row.damaged) + num(row.missing) > num(row.quantity);
            const errors = ["product_id", "quantity", "actual_quantity", "damaged_quantity", "good_quantity", "note"].map(rowError).filter(Boolean) as string[];

            return (
              <li key={row.key} className="px-4 py-4 sm:px-5">
                <div className="flex flex-col gap-3 lg:flex-row lg:items-start">
                  <div className="min-w-0 flex-1 space-y-1.5">
                    <label htmlFor={`line-${row.key}`} className="block text-xs font-medium text-stone-500">
                      Barang #{index + 1}
                    </label>
                    <ProductPicker
                      id={`line-${row.key}`}
                      products={products}
                      value={row.product_id}
                      invalid={Boolean(rowError("product_id"))}
                      onChange={(p) => patch(row.key, { product_id: p?.id ?? null, actual: p && adjustment && !row.product_id ? systemOf(p, bucket) : row.actual })}
                      renderMeta={(p) => `${formatNumber(adjustment ? systemOf(p, bucket) : (p.available_stock ?? p.stock))} ${p.unit}`}
                    />
                    {isDuplicate(row) ? (
                      <p className="flex items-center gap-1.5 text-[11px] font-medium text-amber-600">
                        <Icons.info className="size-3.5 shrink-0" aria-hidden="true" /> Barang ini juga ada di baris lain, jumlahnya akan digabung.
                      </p>
                    ) : null}
                    {product ? (
                      <p className="flex flex-wrap items-center gap-1.5 text-[11px] text-stone-400">
                        <Sku value={product.sku} />
                        {product.is_bundle ? <Badge tone="info">Paket</Badge> : null}
                        {product.is_bundle
                          ? `Bisa dirakit: ${formatNumber(product.available_stock ?? product.stock)} ${product.unit}, isinya dipecah saat disimpan`
                          : `Stok tersedia: ${formatNumber(product.available_stock ?? product.stock)} ${product.unit}`}
                      </p>
                    ) : null}
                    {withLots && !adjustment ? (
                      <div className="grid grid-cols-2 gap-2 pt-1 sm:max-w-md">
                        <Input
                          aria-label={`Kode batch baris ${index + 1}`}
                          value={row.lot_code ?? ""}
                          maxLength={60}
                          placeholder="Batch (opsional)"
                          title="Kosong = kembali ke batch yang dulu dikirim"
                          className="h-9 font-mono uppercase"
                          onChange={(e) => patch(row.key, { lot_code: e.target.value.toUpperCase() })}
                        />
                        <DateInput aria-label={`Kedaluwarsa baris ${index + 1}`} value={row.expiry_date ?? ""} placeholder="Kedaluwarsa" onChange={(e) => patch(row.key, { expiry_date: e.target.value })} />
                      </div>
                    ) : null}
                  </div>

                  <div className={cn("grid gap-3", adjustment ? "grid-cols-3 lg:w-[21rem]" : "grid-cols-3 lg:w-[21rem]")}>
                    {adjustment ? (
                      <>
                        <div className="space-y-1.5">
                          <span className="block text-xs font-medium text-stone-500">Tercatat</span>
                          <p className="flex h-10 items-center justify-center rounded-xl bg-stone-50 text-sm font-semibold text-stone-500 ring-1 ring-inset ring-stone-100 tabular">
                            {product ? formatNumber(system) : "-"}
                          </p>
                        </div>
                        <div className="space-y-1.5">
                          <label htmlFor={`actual-${row.key}`} className="block text-xs font-medium text-stone-500">
                            Hitung Fisik
                          </label>
                          <Input
                            id={`actual-${row.key}`}
                            type="number"
                            min={0}
                            inputMode="numeric"
                            value={row.actual}
                            aria-invalid={Boolean(rowError("actual_quantity")) || undefined}
                            onChange={(e) => patch(row.key, { actual: e.target.value === "" ? "" : Number(e.target.value) })}
                            className="text-center font-semibold"
                          />
                        </div>
                        <div className="space-y-1.5">
                          <span className="block text-xs font-medium text-stone-500">Selisih</span>
                          <p
                            className={cn(
                              "flex h-10 items-center justify-center rounded-xl text-sm font-semibold ring-1 ring-inset tabular",
                              difference > 0 ? "bg-emerald-50 text-emerald-700 ring-emerald-100" : difference < 0 ? "bg-red-50 text-red-700 ring-red-100" : "bg-stone-50 text-stone-400 ring-stone-100",
                            )}
                          >
                            {signed(difference)}
                          </p>
                        </div>
                      </>
                    ) : (
                      <>
                        <div className="space-y-1.5">
                          <label htmlFor={`qty-${row.key}`} className="block text-xs font-medium text-stone-500">
                            Jumlah
                          </label>
                          <Input
                            id={`qty-${row.key}`}
                            type="number"
                            min={1}
                            inputMode="numeric"
                            value={row.quantity}
                            aria-invalid={Boolean(rowError("quantity")) || undefined}
                            onChange={(e) => patch(row.key, { quantity: e.target.value === "" ? "" : Number(e.target.value) })}
                          />
                        </div>
                        <div className="space-y-1.5">
                          <label htmlFor={`dmg-${row.key}`} className="block text-xs font-medium text-stone-500">
                            Rusak
                          </label>
                          <Input
                            id={`dmg-${row.key}`}
                            type="number"
                            min={0}
                            inputMode="numeric"
                            value={row.damaged}
                            aria-invalid={Boolean(rowError("damaged_quantity")) || overChecked || undefined}
                            onChange={(e) => patch(row.key, { damaged: e.target.value === "" ? "" : Number(e.target.value) })}
                          />
                        </div>
                        <div className="space-y-1.5">
                          <label htmlFor={`mis-${row.key}`} className="block text-xs font-medium text-stone-500">
                            Hilang
                          </label>
                          <Input
                            id={`mis-${row.key}`}
                            type="number"
                            min={0}
                            inputMode="numeric"
                            value={row.missing}
                            aria-invalid={overChecked || undefined}
                            onChange={(e) => patch(row.key, { missing: e.target.value === "" ? "" : Number(e.target.value) })}
                          />
                          <p className="text-[11px] text-emerald-600">{formatNumber(good)} layak jual</p>
                        </div>
                      </>
                    )}
                  </div>

                  <div className="flex items-end gap-2 lg:w-60">
                    <div className="min-w-0 flex-1 space-y-1.5">
                      <label htmlFor={`note-${row.key}`} className="block text-xs font-medium text-stone-500">
                        Catatan
                      </label>
                      <Input id={`note-${row.key}`} value={row.note} placeholder="Opsional" maxLength={255} onChange={(e) => patch(row.key, { note: e.target.value })} />
                    </div>
                    <Button type="button" variant="ghost" size="icon" onClick={() => remove(row.key)} aria-label={`Hapus baris ${index + 1}`} className="shrink-0 text-stone-400 hover:text-red-600">
                      <Icons.trash />
                    </Button>
                  </div>
                </div>

                {!adjustment && overChecked ? (
                  <p className="mt-2 flex items-center gap-1.5 text-xs font-medium text-red-600">
                    <Icons.warning className="size-3.5 shrink-0" aria-hidden="true" /> Rusak + hilang melebihi jumlah pada baris ini.
                  </p>
                ) : null}
                {errors.map((message) => (
                  <p key={message} role="alert" className="mt-2 text-xs font-medium text-red-600">
                    {message}
                  </p>
                ))}
              </li>
            );
          })}
        </ol>
      )}
    </section>
  );
}

/** Baris terisi untuk dikirim ke Laravel. */
export function adjustmentPayload(rows: LineRow[]) {
  return rows
    .filter((r) => r.product_id)
    .map((r) => ({ product_id: r.product_id, actual_quantity: r.actual === "" ? "" : r.actual, note: r.note || null }));
}

export function returnPayload(rows: LineRow[]) {
  return rows
    .filter((r) => r.product_id)
    .map((r) => {
      const quantity = num(r.quantity);
      const damaged = num(r.damaged);
      const missing = num(r.missing);
      return {
        product_id: r.product_id,
        quantity: r.quantity === "" ? "" : quantity,
        good_quantity: Math.max(0, quantity - damaged - missing),
        damaged_quantity: damaged,
        missing_quantity: missing,
        note: r.note || null,
        ...(r.lot_code ? { lot_code: r.lot_code } : {}),
        ...(r.expiry_date ? { expiry_date: r.expiry_date } : {}),
      };
    });
}
