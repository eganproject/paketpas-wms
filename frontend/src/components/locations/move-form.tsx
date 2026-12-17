"use client";

import Link from "next/link";
import { useMemo, useState } from "react";
import { WarehouseField } from "@/components/domain/warehouse";
import { Icons } from "@/components/icons";
import { ProductPicker } from "@/components/inbounds/product-picker";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { Input, Select, Textarea } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatNumber } from "@/lib/format";
import type { ValidationErrors } from "@/lib/types";
import { LocationPicker } from "./location-picker";
import { locationOptions, type LocationMoveForm, type ProductLocationStock } from "./types";

interface MoveRow {
  key: string;
  product_id: string;
  from_location_id: string;
  to_location_id: string;
  bucket: "good" | "damaged";
  quantity: number | "";
}

let seq = 0;
const newRow = (row: Partial<MoveRow> = {}): MoveRow => ({ key: `m-${++seq}`, product_id: "", from_location_id: "", to_location_id: "", bucket: "good", quantity: 1, ...row });

/** Form putaway / pindah lokasi (LocationMoveController::store). */
export function LocationMoveFormView({ data, preset }: { data: LocationMoveForm; preset?: { from?: string; to?: string; product?: string } }) {
  const action = useAdminAction();
  const form = useForm({ warehouse_id: String(data.warehouse_id), note: "" });
  const [rows, setRows] = useState<MoveRow[]>(() => {
    if (data.lines.length) {
      return data.lines.map((l) => newRow({ product_id: String(l.product_id), from_location_id: l.from_location_id ? String(l.from_location_id) : "", to_location_id: l.to_location_id ? String(l.to_location_id) : "", quantity: l.quantity }));
    }
    return [newRow({ product_id: preset?.product ?? "", from_location_id: preset?.from ?? "", to_location_id: preset?.to ?? "" })];
  });
  const options = useMemo(() => locationOptions(data.locations, form.values.warehouse_id), [data.locations, form.values.warehouse_id]);
  const products = useMemo(() => data.products.map((p) => ({ id: p.id, sku: p.sku, name: p.name })), [data.products]);
  const total = rows.reduce((sum, row) => sum + (row.product_id ? Number(row.quantity || 0) : 0), 0);

  const update = (index: number, change: Partial<MoveRow>) => setRows((current) => current.map((row, i) => (i === index ? { ...row, ...change } : row)));
  const remove = (index: number) => setRows((current) => (current.length > 1 ? current.filter((_, i) => i !== index) : [newRow()]));

  const save = () =>
    action.mutate(
      {
        method: "POST",
        path: "/admin/location-moves",
        body: {
          warehouse_id: form.values.warehouse_id,
          note: form.values.note || null,
          items: rows.map((row) => ({
            product_id: row.product_id,
            from_location_id: row.from_location_id || null,
            to_location_id: row.to_location_id || null,
            bucket: row.bucket,
            quantity: row.quantity,
          })),
        },
      },
      { onError: (error) => form.setErrors(error.errors) },
    );

  return (
    <form
      noValidate
      className="space-y-5"
      onSubmit={(e) => {
        e.preventDefault();
        save();
      }}
    >
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader title="Informasi" description="Asal kosong = barang yang belum ditempatkan (putaway). Tujuan kosong = dikeluarkan dari rak." />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Nomor Dokumen" hint="Dibuat otomatis oleh sistem.">
              <Input value={data.code} disabled className="font-mono" />
            </Field>
            <WarehouseField
              warehouses={data.warehouses}
              value={form.values.warehouse_id}
              onChange={(v) => {
                form.set("warehouse_id", v);
                setRows((current) => current.map((row) => ({ ...row, from_location_id: "", to_location_id: "" })));
              }}
              error={form.error("warehouse_id")}
            />
            <Field label="Catatan" error={form.error("note")} className="sm:col-span-2">
              <Textarea rows={2} value={form.values.note} onChange={(e) => form.set("note", e.target.value)} placeholder="Opsional" maxLength={1000} />
            </Field>
          </CardBody>
        </Card>
        <Card className="lg:self-start">
          <CardHeader title="Aksi" />
          <CardBody className="space-y-2.5">
            <Button type="submit" variant="primary" className="w-full" loading={action.isPending}>
              <Icons.check /> Simpan & Pindahkan
            </Button>
            <Button asChild variant="ghost" className="w-full">
              <Link href="/location-moves">Batal</Link>
            </Button>
            <p className="flex items-start gap-2 rounded-xl bg-stone-50 p-3 text-[11px] leading-relaxed text-stone-500">
              <Icons.info className="mt-px size-3.5 shrink-0 text-stone-400" aria-hidden="true" />
              Saldo gudang tidak berubah. Kolom lokasi bisa diisi dengan scan QR label lokasi.
            </p>
          </CardBody>
        </Card>
      </div>

      <Card className="overflow-hidden">
        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3.5 sm:px-5">
          <div>
            <h2 className="text-sm font-semibold text-ink">Barang yang Dipindah</h2>
            <p className="mt-0.5 text-xs text-stone-500" aria-live="polite">
              {formatNumber(rows.filter((r) => r.product_id).length)} baris · {formatNumber(total)} unit
            </p>
          </div>
          <Button type="button" size="sm" variant="secondary" onClick={() => setRows((current) => [...current, newRow()])}>
            <Icons.plus /> Tambah Baris
          </Button>
        </div>
        {form.errors.items?.[0] ? (
          <p role="alert" className="px-4 pt-3 text-xs font-medium text-red-600 sm:px-5">
            {form.errors.items[0]}
          </p>
        ) : null}
        <ol className="divide-y divide-line">
          {rows.map((row, index) => (
            <MoveLine
              key={row.key}
              row={row}
              index={index}
              warehouseId={form.values.warehouse_id}
              products={products}
              options={options}
              errors={form.errors}
              onChange={(change) => update(index, change)}
              onRemove={() => remove(index)}
            />
          ))}
        </ol>
      </Card>
    </form>
  );
}

function MoveLine({
  row,
  index,
  warehouseId,
  products,
  options,
  errors,
  onChange,
  onRemove,
}: {
  row: MoveRow;
  index: number;
  warehouseId: string;
  products: Array<{ id: number; sku: string; name: string }>;
  options: Array<{ value: string; label: string }>;
  errors: ValidationErrors;
  onChange: (change: Partial<MoveRow>) => void;
  onRemove: () => void;
}) {
  const { data: stock } = useAdminPage<ProductLocationStock>(row.product_id ? "/admin/location-moves/stock" : null, { product: row.product_id, warehouse: warehouseId });
  const column = row.bucket === "damaged" ? "damaged_stock" : "stock";
  const unplaced = row.bucket === "damaged" ? stock?.unplaced_damaged ?? 0 : stock?.unplaced ?? 0;
  // Asal: lokasi yang berisi barang ini (dengan isinya), plus "belum ditempatkan".
  const fromOptions = (stock?.locations ?? []).filter((l) => l[column] > 0).map((l) => ({ value: String(l.id), label: l.code, hint: `isi ${formatNumber(l[column])}` }));
  const available = row.from_location_id ? stock?.locations.find((l) => String(l.id) === row.from_location_id)?.[column] ?? 0 : unplaced;
  const over = !!stock && Number(row.quantity || 0) > available;
  const err = (field: string) => errors[`items.${index}.${field}`]?.[0];
  const base = `move-${index}`;

  return (
    <li className="space-y-3 px-4 py-4 sm:px-5">
      <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_9rem_6rem_auto]">
        <div className="min-w-0 space-y-1.5">
          <label htmlFor={`${base}-product`} className="block text-xs font-medium text-stone-500">
            Barang #{index + 1}
          </label>
          <ProductPicker
            id={`${base}-product`}
            options={products}
            value={row.product_id}
            onChange={(id) => onChange({ product_id: id, from_location_id: "", to_location_id: "" })}
            invalid={!!err("product_id")}
          />
          {err("product_id") ? <p className="text-xs font-medium text-red-600">{err("product_id")}</p> : null}
        </div>
        <div className="space-y-1.5">
          <label htmlFor={`${base}-bucket`} className="block text-xs font-medium text-stone-500">
            Saldo
          </label>
          <Select
            id={`${base}-bucket`}
            aria-label={`Saldo baris ${index + 1}`}
            value={row.bucket}
            onChange={(e) => onChange({ bucket: e.target.value === "damaged" ? "damaged" : "good", from_location_id: "" })}
            options={[
              { value: "good", label: "Layak jual" },
              { value: "damaged", label: "Karantina" },
            ]}
          />
        </div>
        <div className="space-y-1.5">
          <label htmlFor={`${base}-qty`} className="block text-xs font-medium text-stone-500">
            Jumlah
          </label>
          <Input id={`${base}-qty`} type="number" inputMode="numeric" min={1} value={row.quantity} aria-invalid={over || !!err("quantity") || undefined} onChange={(e) => onChange({ quantity: e.target.value === "" ? "" : Number(e.target.value) })} />
        </div>
        <div className="flex items-end justify-end">
          <Button type="button" variant="ghost" size="icon" onClick={onRemove} aria-label={`Hapus baris ${index + 1}`} className="text-stone-400 hover:bg-red-50 hover:text-red-600">
            <Icons.trash />
          </Button>
        </div>
      </div>
      <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] sm:items-end">
        <div className="space-y-1.5">
          <label htmlFor={`${base}-from`} className="block text-xs font-medium text-stone-500">
            Dari
          </label>
          <LocationPicker
            id={`${base}-from`}
            options={fromOptions}
            emptyLabel={`Belum ditempatkan${stock ? ` (${formatNumber(unplaced)})` : ""}`}
            value={row.from_location_id}
            onChange={(value) => onChange({ from_location_id: value })}
            invalid={!!err("from_location_id")}
            placeholder="Belum ditempatkan"
          />
        </div>
        <Icons.arrowRight className="mx-auto hidden size-4 text-stone-400 sm:mb-3 sm:block" aria-hidden="true" />
        <div className="space-y-1.5">
          <label htmlFor={`${base}-to`} className="block text-xs font-medium text-stone-500">
            Ke lokasi
          </label>
          <LocationPicker
            id={`${base}-to`}
            options={options.filter((o) => o.value !== row.from_location_id)}
            emptyLabel={row.from_location_id ? "Keluarkan dari rak (belum ditempatkan)" : undefined}
            value={row.to_location_id}
            onChange={(value) => onChange({ to_location_id: value })}
            invalid={!!err("to_location_id")}
            placeholder={stock?.suggested_location_id ? `Saran: ${options.find((o) => o.value === String(stock.suggested_location_id))?.label ?? ""}` : "Ketik / scan kode lokasi…"}
          />
        </div>
      </div>
      <div className="space-y-1 text-xs">
        {stock ? (
          <p className="text-stone-500">
            Tersedia di asal: <span className="font-medium text-ink">{formatNumber(available)}</span>
            {stock.locations.length ? <> · di rak: {stock.locations.map((l) => `${l.code} (${formatNumber(l[column])})`).join(", ")}</> : null}
          </p>
        ) : null}
        {over ? <p className="font-medium text-red-600">Jumlah melebihi stok di asal.</p> : null}
        {err("to_location_id") || err("from_location_id") || err("quantity") ? <p className="font-medium text-red-600">{err("to_location_id") ?? err("from_location_id") ?? err("quantity")}</p> : null}
        {!row.to_location_id && !row.from_location_id && stock?.suggested_location_id ? (
          <button type="button" className="font-medium text-brand-600 underline-offset-2 hover:underline" onClick={() => onChange({ to_location_id: String(stock.suggested_location_id) })}>
            Pakai lokasi saran
          </button>
        ) : null}
      </div>
    </li>
  );
}
