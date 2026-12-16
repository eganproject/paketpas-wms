"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { ProductPicker } from "@/components/inbounds/product-picker";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { formatNumber } from "@/lib/format";
import type { ValidationErrors } from "@/lib/types";

/** Baris paket bundling di form barang keluar (admin/outbounds/partials/bundles.blade.php). */
export interface BundleCatalogItem {
  id: number;
  sku: string;
  name: string;
  unit: string;
  /** Masih bisa dijanjikan (sudah dikurangi pesanan lain yang belum diproses). */
  available: number;
  /** Unit barang yang dihasilkan satu paket. */
  units: number;
}

export interface BundleRow {
  key: string;
  bundle_id: string;
  quantity: number | "";
}

let sequence = 0;

export function bundleRow(row: { bundle_id?: number | string | null; quantity?: number | null } = {}): BundleRow {
  sequence += 1;
  return { key: `bundle-${sequence}`, bundle_id: row.bundle_id ? String(row.bundle_id) : "", quantity: Number(row.quantity ?? 1) };
}

export function BundleRows({
  catalog,
  rows,
  onChange,
  errors = {},
}: {
  catalog: BundleCatalogItem[];
  rows: BundleRow[];
  onChange: (rows: BundleRow[]) => void;
  errors?: ValidationErrors;
}) {
  const bundle = (row: BundleRow) => catalog.find((item) => String(item.id) === row.bundle_id);
  const filled = rows.filter((row) => row.bundle_id);
  const packages = filled.reduce((sum, row) => sum + Number(row.quantity || 0), 0);
  const units = filled.reduce((sum, row) => sum + (bundle(row)?.units ?? 0) * Number(row.quantity || 0), 0);
  const isDuplicate = (row: BundleRow) => !!row.bundle_id && rows.filter((other) => other.bundle_id === row.bundle_id).length > 1;
  const update = (index: number, change: Partial<BundleRow>) => onChange(rows.map((row, i) => (i === index ? { ...row, ...change } : row)));
  const add = () => {
    onChange([...rows, bundleRow()]);
    requestAnimationFrame(() => document.getElementById(`bundle-${rows.length}-product`)?.focus());
  };
  const options = catalog.map((item) => ({ id: item.id, sku: item.sku, name: item.name }));
  const listError = errors.bundles?.[0];

  return (
    <Card className="overflow-hidden">
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line px-4 py-3.5 sm:px-5">
        <div>
          <h2 className="text-sm font-semibold text-ink">Paket Bundling</h2>
          <p className="mt-0.5 text-xs text-stone-500" aria-live="polite">
            {filled.length ? (
              <>
                {filled.length} paket · <span className="font-medium text-ink">{formatNumber(packages)}</span> dipesan · menghasilkan{" "}
                <span className="font-medium text-ink">{formatNumber(units)}</span> unit barang
              </>
            ) : (
              "Opsional. Paket dipecah menjadi barang isinya saat dokumen disimpan."
            )}
          </p>
        </div>
        {catalog.length ? (
          <Button type="button" size="sm" variant="secondary" onClick={add}>
            <Icons.plus /> Tambah Paket
          </Button>
        ) : null}
      </div>
      {listError ? (
        <p role="alert" className="px-4 pt-3 text-xs font-medium text-red-600 sm:px-5">
          {listError}
        </p>
      ) : null}
      {catalog.length === 0 ? (
        <p className="flex items-start gap-2.5 px-4 py-4 text-xs text-stone-500 sm:px-5">
          <Icons.info className="mt-px size-4 shrink-0 text-stone-300" aria-hidden="true" />
          <span>
            Belum ada paket bundling yang aktif. Susun dulu di{" "}
            <Link href="/products?type=bundle" className="font-medium text-ink underline-offset-4 hover:underline">
              master barang
            </Link>
            .
          </span>
        </p>
      ) : rows.length === 0 ? (
        <p className="flex items-start gap-2.5 px-4 py-4 text-xs text-stone-500 sm:px-5">
          <Icons.info className="mt-px size-4 shrink-0 text-stone-300" aria-hidden="true" />
          Belum ada paket pada dokumen ini. Barang yang dipesan lepas cukup diisi di baris barang di bawah.
        </p>
      ) : (
        <ol className="divide-y divide-line">
          {rows.map((row, index) => {
            const b = bundle(row);
            const over = !!b && Number(row.quantity || 0) > b.available;
            const base = `bundle-${index}`;
            const idError = errors[`bundles.${index}.bundle_id`]?.[0];
            const qtyError = errors[`bundles.${index}.quantity`]?.[0];
            return (
              <li key={row.key} className="px-4 py-4 sm:px-5">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                  <div className="min-w-0 flex-1 space-y-1.5">
                    <label htmlFor={`${base}-product`} className="block text-xs font-medium text-stone-500">
                      Paket #{index + 1}
                    </label>
                    <ProductPicker id={`${base}-product`} options={options} value={row.bundle_id} onChange={(id) => update(index, { bundle_id: id })} placeholder="Pilih paket…" invalid={!!idError} />
                    {isDuplicate(row) ? (
                      <p className="flex items-center gap-1.5 text-[11px] font-medium text-red-600">
                        <Icons.warning className="size-3.5 shrink-0" aria-hidden="true" />
                        Paket ini sudah ada di baris lain. Gabungkan jumlahnya menjadi satu baris.
                      </p>
                    ) : null}
                    {b ? (
                      <p className="flex flex-wrap items-center gap-1.5">
                        <span className="inline-flex items-center gap-1 rounded-md bg-stone-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-stone-800 ring-1 ring-inset ring-stone-200">
                          <span className="opacity-50">SKU</span> {b.sku}
                        </span>
                        <span className="text-[11px] text-stone-400">
                          Masih bisa dijanjikan: {formatNumber(b.available)} · berisi {formatNumber(b.units)} unit barang
                        </span>
                      </p>
                    ) : null}
                    {idError ? (
                      <p role="alert" className="text-xs font-medium text-red-600">
                        {idError}
                      </p>
                    ) : null}
                  </div>
                  <div className="flex items-start gap-2">
                    <div className="w-full space-y-1.5 sm:w-36">
                      <label htmlFor={`${base}-qty`} className="block text-xs font-medium text-stone-500">
                        Jumlah
                      </label>
                      <Input
                        id={`${base}-qty`}
                        type="number"
                        inputMode="numeric"
                        min={1}
                        value={row.quantity}
                        aria-invalid={over || !!qtyError || undefined}
                        onChange={(e) => update(index, { quantity: e.target.value === "" ? "" : Number(e.target.value) })}
                      />
                      {qtyError ? (
                        <p role="alert" className="text-xs font-medium text-red-600">
                          {qtyError}
                        </p>
                      ) : null}
                    </div>
                    <div className="pt-6">
                      <Button type="button" variant="ghost" size="icon" onClick={() => onChange(rows.filter((_, i) => i !== index))} aria-label={`Hapus paket ${index + 1}`} title="Hapus baris" className="text-stone-400 hover:bg-red-50 hover:text-red-600">
                        <Icons.trash />
                      </Button>
                    </div>
                  </div>
                </div>
                {over && b ? (
                  <p className="mt-2 flex items-center gap-1.5 text-xs font-medium text-red-600">
                    <Icons.warning className="size-3.5 shrink-0" aria-hidden="true" />
                    Melebihi yang masih bisa dijanjikan ({formatNumber(b.available)}). Angka itu sudah dikurangi pesanan lain yang belum diproses.
                  </p>
                ) : null}
              </li>
            );
          })}
        </ol>
      )}
    </Card>
  );
}
