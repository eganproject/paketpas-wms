"use client";

import { cn } from "@/lib/utils";
import Link from "next/link";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { DateInput, Input, Select, Textarea } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { dateInputValue, formatRupiah, todayIso } from "@/lib/format";
import { WarehouseField, defaultWarehouseId, type WarehouseOption } from "@/components/domain/warehouse";
import { ItemPicker } from "./item-picker";
import { NumberInput, TotalRow, num, rowError } from "./kit";
import { MoneyInput } from "@/components/ui/money-input";
import type { MaterialOption, PurchaseOrderRow, SupplierRef } from "./types";

export interface PurchaseOrderFormData {
  order: PurchaseOrderRow | null;
  code: string;
  suppliers: SupplierRef[];
  materials: MaterialOption[];
  products: Array<{ id: number; sku: string; name: string; unit: string; cost?: number | null }>;
  materials_enabled: boolean;
  warehouses: WarehouseOption[];
}

interface Row {
  key: number;
  item_type: "material" | "product";
  material_id: string;
  product_id: string;
  quantity: string;
  unit_price: string;
  note: string;
}

let seq = 0;

export function PurchaseOrderForm({ data }: { data: PurchaseOrderFormData }) {
  const order = data.order;
  const action = useAdminAction();
  const defaultType = data.materials_enabled ? "material" : "product";
  const newRow = (): Row => ({ key: ++seq, item_type: defaultType, material_id: "", product_id: "", quantity: "", unit_price: "", note: "" });
  const form = useForm({
    supplier_id: order ? String(order.supplier_id) : "",
    warehouse_id: order?.warehouse_id ? String(order.warehouse_id) : defaultWarehouseId(data.warehouses),
    date: order ? dateInputValue(order.date) : todayIso(),
    expected_date: order?.expected_date ? dateInputValue(order.expected_date) : "",
    reference: order?.reference ?? "",
    note: order?.note ?? "",
  });
  const [rows, setRows] = useState<Row[]>(
    order?.items?.length
      ? order.items.map((item) => ({
          key: ++seq,
          item_type: item.item_type,
          material_id: item.material_id ? String(item.material_id) : "",
          product_id: item.product_id ? String(item.product_id) : "",
          quantity: String(item.quantity),
          unit_price: String(item.unit_price ?? ""),
          note: item.note ?? "",
        }))
      : [newRow()],
  );
  const update = (i: number, change: Partial<Row>) => setRows(rows.map((r, idx) => (idx === i ? { ...r, ...change } : r)));
  const total = rows.reduce((sum, r) => sum + num(r.quantity) * num(r.unit_price), 0);

  const submit = (place: boolean) =>
    action.mutate(
      {
        method: order ? "PUT" : "POST",
        path: order ? `/admin/purchase-orders/${order.id}` : "/admin/purchase-orders",
        body: { ...form.values, place: place ? 1 : 0, items: rows.map(({ key, ...r }) => r) },
      },
      { onError: (error) => form.setErrors(error.errors) },
    );

  return (
    <form
      noValidate
      className="space-y-5"
      onSubmit={(e) => {
        e.preventDefault();
        submit(false);
      }}
    >
      <Card>
        <CardHeader title="Data PO" description={`Nomor: ${data.code}`} />
        <CardBody className="grid grid-cols-2 gap-4 lg:grid-cols-4">
          <Field label="Pemasok" required error={form.error("supplier_id")} className="col-span-2">
            <Select value={form.values.supplier_id} onChange={(e) => form.set("supplier_id", e.target.value)} placeholder="Pilih pemasok" options={data.suppliers.map((s) => ({ value: s.id, label: `${s.name} (${s.code})` }))} />
          </Field>
          <Field label="Tanggal PO" required error={form.error("date")}>
            <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} required />
          </Field>
          <Field label="Perkiraan Datang" error={form.error("expected_date")}>
            <DateInput value={form.values.expected_date} min={form.values.date} onChange={(e) => form.set("expected_date", e.target.value)} />
          </Field>
          <WarehouseField warehouses={data.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} label="Gudang tujuan" hint="Bawaan saat terima barang; bisa diganti per penerimaan." className="col-span-2" />
          <Field label="Referensi" hint="Nomor penawaran / pesanan di pemasok." error={form.error("reference")} className="col-span-2">
            <Input value={form.values.reference} onChange={(e) => form.set("reference", e.target.value)} maxLength={100} />
          </Field>
          <Field label="Catatan" error={form.error("note")} className="col-span-2">
            <Textarea rows={1} value={form.values.note} onChange={(e) => form.set("note", e.target.value)} maxLength={2000} />
          </Field>
        </CardBody>
      </Card>

      <Card className="overflow-hidden">
        <CardHeader
          title="Barang Dipesan"
          description={data.materials_enabled ? "Bahan baku boleh desimal (12,5 m); barang jadi bilangan bulat." : "Barang jadi yang dibeli dari pemasok."}
          action={
            <Button type="button" size="sm" variant="secondary" onClick={() => setRows([...rows, newRow()])}>
              <Icons.plus /> Tambah Baris
            </Button>
          }
        />
        {form.errors.items ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.items.join(" ")}</p> : null}
        <div className="divide-y divide-line">
          {rows.map((row, i) => {
            const material = data.materials.find((m) => String(m.id) === row.material_id);
            const product = data.products.find((p) => String(p.id) === row.product_id);
            const unit = row.item_type === "material" ? material?.unit : product?.unit;
            const err = (f: string) => rowError(form.errors, `items.${i}.${f}`);
            return (
              <div key={row.key} className={cn("grid grid-cols-2 items-start gap-3 px-4 py-3 sm:px-5 [&>*]:min-w-0", data.materials_enabled ? "lg:grid-cols-[9rem_minmax(0,1fr)_7rem_9.5rem_auto]" : "lg:grid-cols-[minmax(0,1fr)_7rem_9.5rem_auto]")}>
                {data.materials_enabled ? (
                  <div className="col-span-2 sm:col-span-1">
                    <Select value={row.item_type} onChange={(e) => update(i, { item_type: e.target.value as Row["item_type"], material_id: "", product_id: "" })} options={[{ value: "material", label: "Bahan baku" }, { value: "product", label: "Barang jadi" }]} aria-label="Jenis" />
                  </div>
                ) : null}
                <div className={data.materials_enabled ? "col-span-2 sm:col-span-1" : "col-span-2 lg:col-span-1"}>
                  {row.item_type === "material" ? (
                    <ItemPicker items={data.materials} value={row.material_id} onChange={(v) => update(i, { material_id: v, unit_price: row.unit_price || String(data.materials.find((m) => String(m.id) === v)?.cost ?? "") })} placeholder="Pilih bahan…" label={`Bahan baris ${i + 1}`} invalid={!!err("material_id")} />
                  ) : (
                    <ItemPicker items={data.products} value={row.product_id} onChange={(v) => update(i, { product_id: v, unit_price: row.unit_price || String(data.products.find((p) => String(p.id) === v)?.cost ?? "") })} placeholder="Pilih barang…" label={`Barang baris ${i + 1}`} invalid={!!err("product_id")} />
                  )}
                  {err("material_id") || err("product_id") || err("item_type") ? <p className="mt-1 text-xs text-red-600">{err("material_id") ?? err("product_id") ?? err("item_type")}</p> : null}
                </div>
                <div>
                  <NumberInput value={row.quantity} onChange={(v) => update(i, { quantity: v })} placeholder={`Jumlah${unit ? ` (${unit})` : ""}`} aria-label="Jumlah" aria-invalid={!!err("quantity")} step={row.item_type === "product" ? "1" : "any"} />
                  {err("quantity") ? <p className="mt-1 text-xs text-red-600">{err("quantity")}</p> : null}
                </div>
                <div>
                  <MoneyInput inputClassName="text-right" decimals={2} value={row.unit_price} onValueChange={(v) => update(i, { unit_price: v })} placeholder="Harga/satuan" aria-label="Harga per satuan" aria-invalid={!!err("unit_price")} />
                  {err("unit_price") ? <p className="mt-1 text-xs text-red-600">{err("unit_price")}</p> : null}
                </div>
                <div className="col-span-2 flex items-center justify-end gap-2 lg:col-span-1">
                  <span className="tabular text-sm font-medium text-ink">{formatRupiah(num(row.quantity) * num(row.unit_price))}</span>
                  <Button type="button" variant="ghost" size="icon-sm" aria-label="Hapus baris" onClick={() => setRows(rows.length > 1 ? rows.filter((_, idx) => idx !== i) : [newRow()])}>
                    <Icons.trash />
                  </Button>
                </div>
              </div>
            );
          })}
        </div>
        <div className="border-t border-line px-5 py-3">
          <TotalRow label="Total PO" value={formatRupiah(total)} strong />
        </div>
      </Card>

      <div className="flex flex-wrap justify-end gap-2">
        <Button asChild variant="secondary">
          <Link href={order ? `/purchase-orders/detail?id=${order.id}` : "/purchase-orders"}>Batal</Link>
        </Button>
        <Button type="submit" variant="secondary" loading={action.isPending}>
          <Icons.save /> Simpan Draft
        </Button>
        <Button type="button" variant="primary" loading={action.isPending} onClick={() => submit(true)}>
          <Icons.send /> Simpan & Pesan
        </Button>
      </div>
    </form>
  );
}
