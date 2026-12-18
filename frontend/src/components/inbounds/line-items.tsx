"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Alert, EmptyState } from "@/components/ui/feedback";
import { DateInput, Input } from "@/components/ui/input";
import { LocationPicker } from "@/components/locations/location-picker";
import { formatNumber } from "@/lib/format";
import type { ValidationErrors } from "@/lib/types";
import { cn } from "@/lib/utils";
import { ProductPicker } from "./product-picker";

/**
 * Editor baris barang (admin/partials/line-items.blade.php + line-items.js)
 * untuk mode barang masuk (dengan jumlah rusak) dan barang keluar (dengan
 * peringatan stok).
 */
export type LineMode = "inbound" | "outbound";

export interface CatalogItem {
  id: number;
  sku: string;
  name: string;
  unit: string;
  /** Stok tersedia; untuk paket: berapa yang bisa dirakit. */
  stock: number;
  is_bundle: boolean;
  /** Isi per koli; barang yang punya angka ini diisi dalam koli + pcs lepas (mode inbound). */
  units_per_carton?: number | null;
}

export interface LineRow {
  key: string;
  product_id: string;
  quantity: number | "";
  damaged: number | "";
  /** Jumlah koli dan pcs lepas, hanya untuk barang yang punya isi per koli. */
  cartons: number | "";
  loose: number | "";
  note: string;
  /** Lokasi rak tujuan (modul Lokasi Rak), kosong = antrean putaway. */
  location_id: string;
  /** Kode batch & tanggal kedaluwarsa (modul Batch & Kedaluwarsa). */
  lot_code: string;
  expiry_date: string;
}

let sequence = 0;

export function lineRow(row: { product_id?: number | string | null; quantity?: number | null; damaged?: number | null; cartons?: number | null; loose?: number | null; note?: string | null; location_id?: number | string | null; lot_code?: string | null; expiry_date?: string | null } = {}): LineRow {
  sequence += 1;
  return {
    key: `row-${sequence}`,
    product_id: row.product_id === null || row.product_id === undefined ? "" : String(row.product_id),
    quantity: Number(row.quantity ?? 1),
    damaged: Number(row.damaged ?? 0),
    cartons: Number(row.cartons ?? 0),
    loose: Number(row.loose ?? 0),
    note: row.note ?? "",
    location_id: row.location_id === null || row.location_id === undefined ? "" : String(row.location_id),
    lot_code: row.lot_code ?? "",
    expiry_date: row.expiry_date ? String(row.expiry_date).slice(0, 10) : "",
  };
}

export function initialRows(rows: Array<Parameters<typeof lineRow>[0]> | null | undefined): LineRow[] {
  return rows && rows.length ? rows.map(lineRow) : [lineRow()];
}

const num = (value: number | "") => Number(value || 0);

/** Isi per koli barang baris ini, atau 0 bila tidak diterima per koli. */
export function cartonSize(row: LineRow, catalog: CatalogItem[] | undefined): number {
  const item = catalog?.find((p) => String(p.id) === row.product_id);
  return item && !item.is_bundle ? Number(item.units_per_carton || 0) : 0;
}

/** Jumlah total (satuan dasar) baris: koli × isi + pcs lepas, atau jumlah biasa. */
export function rowQuantity(row: LineRow, catalog: CatalogItem[] | undefined, mode: LineMode): number | "" {
  const size = mode === "inbound" ? cartonSize(row, catalog) : 0;
  if (!size) return row.quantity;
  return num(row.cartons) * size + num(row.loose);
}

/**
 * Baris siap kirim ke Laravel (items[i][...]). Baris tanpa barang dibuang
 * server. Untuk baris koli, server menghitung ulang jumlahnya dari isi per
 * koli di master barang.
 */
export function rowsPayload(rows: LineRow[], mode: LineMode, catalog?: CatalogItem[]) {
  return rows.map((row) => {
    const size = mode === "inbound" ? cartonSize(row, catalog) : 0;
    return {
      product_id: row.product_id,
      quantity: rowQuantity(row, catalog, mode),
      ...(mode === "inbound" ? { damaged_quantity: row.damaged === "" ? 0 : row.damaged } : {}),
      ...(size ? { carton_quantity: num(row.cartons), loose_quantity: num(row.loose) } : {}),
      note: row.note,
      ...(row.location_id ? { location_id: row.location_id } : {}),
      ...(row.lot_code ? { lot_code: row.lot_code } : {}),
      ...(row.expiry_date ? { expiry_date: row.expiry_date } : {}),
    };
  });
}

export function lineSummary(rows: LineRow[], catalog: CatalogItem[], mode: LineMode = "inbound") {
  const filled = rows.filter((row) => row.product_id);
  const product = (row: LineRow) => catalog.find((item) => String(item.id) === row.product_id);
  const qty = (row: LineRow) => num(rowQuantity(row, catalog, mode));
  return {
    filled: filled.length,
    total: filled.reduce((sum, row) => sum + qty(row), 0),
    cartons: mode === "inbound" ? filled.reduce((sum, row) => sum + (cartonSize(row, catalog) ? num(row.cartons) : 0), 0) : 0,
    good: filled.reduce((sum, row) => sum + Math.max(0, qty(row) - num(row.damaged)), 0),
    damaged: filled.reduce((sum, row) => sum + num(row.damaged), 0),
    overStock: rows.some((row) => {
      const p = product(row);
      return p ? p.stock - num(row.quantity) < 0 : false;
    }),
  };
}

function rowError(errors: ValidationErrors, index: number, field: string): string | undefined {
  return errors[`items.${index}.${field}`]?.[0];
}

export function LineItems({
  mode,
  catalog,
  rows,
  onChange,
  errors = {},
  title = "Baris Barang",
  aside,
  withNote = true,
  emptyState,
  locations,
  locationRequired = false,
  lots,
}: {
  mode: LineMode;
  catalog: CatalogItem[];
  rows: LineRow[];
  onChange: (rows: LineRow[]) => void;
  errors?: ValidationErrors;
  title?: string;
  aside?: React.ReactNode;
  /** Kolom catatan per baris (pindah stok tidak menyimpannya). */
  withNote?: boolean;
  /** Pengganti tampilan kosong bawaan bila katalog kosong. */
  emptyState?: React.ReactNode;
  /** Pilihan lokasi rak (modul Lokasi Rak, sudah disaring per gudang). Tanpa ini kolom lokasi tidak tampil. */
  locations?: Array<{ value: string; label: string }>;
  locationRequired?: boolean;
  /** Kolom batch & kedaluwarsa (modul Batch & Kedaluwarsa). Tanpa ini kolomnya tidak tampil. */
  lots?: { codeRequired?: boolean; expiryRequired?: boolean; codeHint?: string };
}) {
  const withDamaged = mode === "inbound";
  const checkStock = mode === "outbound";
  const summary = lineSummary(rows, catalog, mode);
  const product = (row: LineRow) => catalog.find((item) => String(item.id) === row.product_id);
  const isDuplicate = (row: LineRow) => !!row.product_id && rows.filter((other) => other.product_id === row.product_id && other.location_id === row.location_id && other.lot_code.toUpperCase() === row.lot_code.toUpperCase() && other.expiry_date === row.expiry_date).length > 1;

  const update = (index: number, change: Partial<LineRow>) => onChange(rows.map((row, i) => (i === index ? { ...row, ...change } : row)));
  const remove = (index: number) => {
    const next = rows.filter((_, i) => i !== index);
    onChange(next.length ? next : [lineRow()]);
  };
  const add = () => {
    onChange([...rows, lineRow()]);
    // Fokus ke pemilih barang baris baru, seperti tom-select di Blade.
    requestAnimationFrame(() => document.getElementById(`line-${mode}-${rows.length}-product`)?.focus());
  };
  const itemsError = errors.items?.[0];
  const options = catalog.map((item) => ({ id: item.id, sku: item.sku, name: item.name }));

  return (
    <Card className="overflow-hidden">
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line px-4 py-3.5 sm:px-5">
        <div>
          <h2 className="text-sm font-semibold text-ink">{title}</h2>
          <p className="mt-0.5 text-xs text-stone-500" aria-live="polite">
            {formatNumber(summary.filled)} baris · total <span className="font-medium text-ink">{formatNumber(summary.total)}</span> unit
            {summary.cartons ? (
              <>
                {" "}
                (<span className="font-medium text-ink">{formatNumber(summary.cartons)}</span> koli)
              </>
            ) : null}
            {withDamaged ? (
              <>
                {" "}
                · <span className="font-medium text-emerald-600">{formatNumber(summary.good)}</span> layak jual ·{" "}
                <span className="font-medium text-red-600">{formatNumber(summary.damaged)}</span> rusak
              </>
            ) : null}
          </p>
          {aside}
        </div>
        {catalog.length ? (
          <Button type="button" size="sm" variant="secondary" onClick={add}>
            <Icons.plus /> Tambah Baris
          </Button>
        ) : null}
      </div>

      {itemsError ? (
        <p role="alert" className="px-4 pt-3 text-xs font-medium text-red-600 sm:px-5">
          {itemsError}
        </p>
      ) : null}

      {catalog.length === 0 && emptyState ? (
        emptyState
      ) : catalog.length === 0 ? (
        <EmptyState
          icon={Icons.package}
          title="Belum ada barang aktif"
          description="Tambahkan barang di menu Barang sebelum membuat dokumen."
          action={
            <Can ability="products.create">
              <Button asChild variant="primary">
                <Link href="/products/create">
                  <Icons.plus /> Tambah Barang
                </Link>
              </Button>
            </Can>
          }
        />
      ) : (
        <ol className="divide-y divide-line">
          {rows.map((row, index) => {
            const p = product(row);
            const overStock = checkStock && p ? p.stock - num(row.quantity) < 0 : false;
            const size = withDamaged ? cartonSize(row, catalog) : 0;
            const quantity = num(rowQuantity(row, catalog, mode));
            const overDamaged = withDamaged && num(row.damaged) > quantity;
            const cartonError = rowError(errors, index, "carton_quantity") ?? rowError(errors, index, "loose_quantity");
            const base = `line-${mode}-${index}`;
            const productError = rowError(errors, index, "product_id");
            const quantityError = rowError(errors, index, "quantity");
            const damagedError = rowError(errors, index, "damaged_quantity");
            const noteError = rowError(errors, index, "note");
            return (
              <li key={row.key} className="px-4 py-4 sm:px-5">
                <div className={cn("grid gap-3", withDamaged ? (size ? "sm:grid-cols-[minmax(0,1fr)_12rem_6rem_minmax(0,12rem)_auto]" : "sm:grid-cols-[minmax(0,1fr)_6rem_6rem_minmax(0,12rem)_auto]") : withNote ? "sm:grid-cols-[minmax(0,1fr)_7rem_minmax(0,14rem)_auto]" : "sm:grid-cols-[minmax(0,1fr)_7rem_auto]")}>
                  <div className="min-w-0 space-y-1.5">
                    <label htmlFor={`${base}-product`} className="block text-xs font-medium text-stone-500">
                      Barang #{index + 1}
                    </label>
                    <ProductPicker
                      id={`${base}-product`}
                      options={options}
                      value={row.product_id}
                      onChange={(id) => update(index, { product_id: id })}
                      invalid={!!productError}
                      aria-describedby={`${base}-info`}
                    />
                    <div id={`${base}-info`} className="space-y-1">
                      {isDuplicate(row) ? (
                        <p className="flex items-center gap-1.5 text-[11px] font-medium text-amber-600">
                          <Icons.info className="size-3.5 shrink-0" aria-hidden="true" />
                          Barang ini juga ada di baris lain, jumlahnya akan digabung.
                        </p>
                      ) : null}
                      {p ? (
                        <p className="flex flex-wrap items-center gap-1.5">
                          <span className="inline-flex items-center gap-1 rounded-md bg-stone-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-stone-800 ring-1 ring-inset ring-stone-200">
                            <span className="opacity-50">SKU</span> {p.sku}
                          </span>
                          {p.is_bundle ? <Badge tone="info">Paket</Badge> : null}
                          <span className="text-[11px] text-stone-400">
                            {p.is_bundle
                              ? `Bisa dirakit: ${formatNumber(p.stock)} ${p.unit}, isinya dipecah saat disimpan`
                              : `Stok tersedia: ${formatNumber(p.stock)} ${p.unit}`}
                          </span>
                        </p>
                      ) : null}
                      {productError ? (
                        <p role="alert" className="text-xs font-medium text-red-600">
                          {productError}
                        </p>
                      ) : null}
                    </div>
                    {locations ? (
                      <div className="flex flex-wrap items-center gap-2 pt-1">
                        <label htmlFor={`${base}-location`} className="flex items-center gap-1 text-[11px] font-medium text-stone-500">
                          <Icons.mapPin className="size-3.5" aria-hidden="true" /> Simpan di rak{locationRequired ? " *" : ""}
                        </label>
                        <LocationPicker
                          id={`${base}-location`}
                          label={`Lokasi rak baris ${index + 1}`}
                          value={row.location_id}
                          onChange={(value) => update(index, { location_id: value })}
                          emptyLabel={locationRequired ? undefined : "Nanti (antrean putaway)"}
                          placeholder={locationRequired ? "Pilih / scan lokasi…" : "Nanti (antrean putaway)"}
                          options={locations}
                          size="sm"
                          className="min-w-0 flex-1 sm:max-w-60"
                          invalid={!!rowError(errors, index, "location_id")}
                        />
                        {rowError(errors, index, "location_id") ? (
                          <p role="alert" className="w-full text-xs font-medium text-red-600">
                            {rowError(errors, index, "location_id")}
                          </p>
                        ) : null}
                      </div>
                    ) : null}
                    {lots ? (
                      <div className="grid grid-cols-1 gap-2 pt-1 sm:grid-cols-2 sm:max-w-md">
                        <div className="space-y-1">
                          <label htmlFor={`${base}-lot`} className="flex items-center gap-1 text-[11px] font-medium text-stone-500">
                            <Icons.tag className="size-3.5" aria-hidden="true" /> Kode batch{lots.codeRequired ? " *" : ""}
                          </label>
                          <Input
                            id={`${base}-lot`}
                            value={row.lot_code}
                            maxLength={60}
                            placeholder={lots.codeRequired ? "Mis. B2401" : lots.codeHint ?? "Kosong = nomor dokumen"}
                            className="h-9 font-mono uppercase"
                            aria-invalid={!!rowError(errors, index, "lot_code") || undefined}
                            onChange={(e) => update(index, { lot_code: e.target.value.toUpperCase() })}
                          />
                          {rowError(errors, index, "lot_code") ? (
                            <p role="alert" className="text-xs font-medium text-red-600">
                              {rowError(errors, index, "lot_code")}
                            </p>
                          ) : null}
                        </div>
                        <div className="space-y-1">
                          <label htmlFor={`${base}-expiry`} className="flex items-center gap-1 text-[11px] font-medium text-stone-500">
                            <Icons.calendar className="size-3.5" aria-hidden="true" /> Kedaluwarsa{lots.expiryRequired ? " *" : ""}
                          </label>
                          <DateInput
                            id={`${base}-expiry`}
                            value={row.expiry_date}
                            placeholder={lots.expiryRequired ? "Pilih tanggal" : "Tidak ada"}
                            aria-invalid={!!rowError(errors, index, "expiry_date") || undefined}
                            onChange={(e) => update(index, { expiry_date: e.target.value })}
                          />
                          {rowError(errors, index, "expiry_date") ? (
                            <p role="alert" className="text-xs font-medium text-red-600">
                              {rowError(errors, index, "expiry_date")}
                            </p>
                          ) : null}
                        </div>
                      </div>
                    ) : null}
                  </div>
                  <div className="grid grid-cols-2 gap-3 sm:contents">
                    {size ? (
                      <div className="space-y-1.5">
                        <div className="grid grid-cols-2 gap-2">
                          <div className="space-y-1.5">
                            <label htmlFor={`${base}-cartons`} className="block text-xs font-medium text-stone-500">
                              Koli
                            </label>
                            <Input
                              id={`${base}-cartons`}
                              type="number"
                              inputMode="numeric"
                              min={0}
                              value={row.cartons}
                              aria-invalid={!!cartonError || undefined}
                              onChange={(e) => update(index, { cartons: e.target.value === "" ? "" : Number(e.target.value) })}
                            />
                          </div>
                          <div className="space-y-1.5">
                            <label htmlFor={`${base}-loose`} className="block text-xs font-medium text-stone-500">
                              {p?.unit || "pcs"} lepas
                            </label>
                            <Input
                              id={`${base}-loose`}
                              type="number"
                              inputMode="numeric"
                              min={0}
                              value={row.loose}
                              onChange={(e) => update(index, { loose: e.target.value === "" ? "" : Number(e.target.value) })}
                            />
                          </div>
                        </div>
                        <p className="text-[11px] text-stone-500">
                          1 koli = {formatNumber(size)} {p?.unit} · total <span className="font-medium text-ink">{formatNumber(quantity)}</span> {p?.unit}
                        </p>
                        {cartonError || quantityError ? (
                          <p role="alert" className="text-xs font-medium text-red-600">
                            {cartonError || quantityError}
                          </p>
                        ) : null}
                      </div>
                    ) : (
                      <div className="space-y-1.5">
                        <label htmlFor={`${base}-qty`} className="block text-xs font-medium text-stone-500">
                          Jumlah
                        </label>
                        <Input
                          id={`${base}-qty`}
                          type="number"
                          inputMode="numeric"
                          min={1}
                          value={row.quantity}
                          aria-invalid={overStock || !!quantityError || undefined}
                          onChange={(e) => update(index, { quantity: e.target.value === "" ? "" : Number(e.target.value) })}
                        />
                        {quantityError ? (
                          <p role="alert" className="text-xs font-medium text-red-600">
                            {quantityError}
                          </p>
                        ) : null}
                      </div>
                    )}
                    {withDamaged ? (
                      <div className="space-y-1.5">
                        <label htmlFor={`${base}-damaged`} className="block text-xs font-medium text-stone-500">
                          Rusak
                        </label>
                        <Input
                          id={`${base}-damaged`}
                          type="number"
                          inputMode="numeric"
                          min={0}
                          value={row.damaged}
                          aria-invalid={overDamaged || !!damagedError || undefined}
                          onChange={(e) => update(index, { damaged: e.target.value === "" ? "" : Number(e.target.value) })}
                        />
                        <p className="text-[11px] text-emerald-600">{formatNumber(Math.max(0, quantity - num(row.damaged)))} layak jual</p>
                        {damagedError ? (
                          <p role="alert" className="text-xs font-medium text-red-600">
                            {damagedError}
                          </p>
                        ) : null}
                      </div>
                    ) : null}
                  </div>
                  {withNote ? (
                  <div className="space-y-1.5">
                    <label htmlFor={`${base}-note`} className="block text-xs font-medium text-stone-500">
                      Catatan
                    </label>
                    <Input id={`${base}-note`} value={row.note} placeholder="Opsional" maxLength={255} aria-invalid={!!noteError || undefined} onChange={(e) => update(index, { note: e.target.value })} />
                    {noteError ? (
                      <p role="alert" className="text-xs font-medium text-red-600">
                        {noteError}
                      </p>
                    ) : null}
                  </div>
                  ) : null}
                  <div className="flex items-end justify-end">
                    <Button type="button" variant="ghost" size="icon" onClick={() => remove(index)} aria-label={`Hapus baris ${index + 1}`} title="Hapus baris" className="text-stone-400 hover:bg-red-50 hover:text-red-600">
                      <Icons.trash />
                    </Button>
                  </div>
                </div>
                {overDamaged ? (
                  <p className="mt-2 flex items-center gap-1.5 text-xs font-medium text-red-600">
                    <Icons.warning className="size-3.5 shrink-0" aria-hidden="true" />
                    Jumlah rusak melebihi jumlah yang diterima pada baris ini.
                  </p>
                ) : null}
                {overStock && p ? (
                  <p className="mt-2 flex items-center gap-1.5 text-xs font-medium text-red-600">
                    <Icons.warning className="size-3.5 shrink-0" aria-hidden="true" />
                    Melebihi stok tersedia ({formatNumber(p.stock)} {p.unit}).
                  </p>
                ) : null}
              </li>
            );
          })}
        </ol>
      )}

      {checkStock && summary.overStock ? (
        <div className="border-t border-line p-4 sm:px-5">
          <Alert tone="warning">Ada baris yang melebihi stok tersedia. Dokumen tetap bisa disimpan sebagai draft, tetapi tidak dapat diproses.</Alert>
        </div>
      ) : null}
    </Card>
  );
}
