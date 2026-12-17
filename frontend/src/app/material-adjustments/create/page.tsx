"use client";

import { cn } from "@/lib/utils";
import Link from "next/link";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { DateInput, Input, Select } from "@/components/ui/input";
import { ItemPicker } from "@/components/manufacturing/item-picker";
import { NumberInput, PageShell, formatQty, rowError } from "@/components/manufacturing/kit";
import { MoneyInput } from "@/components/ui/money-input";
import type { MaterialOption, OptionRowList } from "@/components/manufacturing/types";
import { WarehouseField, defaultWarehouseId, hasManyWarehouses, type WarehouseOption } from "@/components/domain/warehouse";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatRupiah, todayIso } from "@/lib/format";

interface Data {
  code: string;
  reasons: OptionRowList;
  materials: MaterialOption[];
  warehouses: WarehouseOption[];
  /** material_id => warehouse_id => saldo */
  warehouse_stocks: Record<string, Record<string, number>>;
  selected: number | null;
}

interface Row {
  key: number;
  material_id: string;
  direction: "in" | "out";
  quantity: string;
  unit_cost: string;
  note: string;
}

let seq = 0;
const newRow = (material?: number | null): Row => ({ key: ++seq, material_id: material ? String(material) : "", direction: "in", quantity: "", unit_cost: "", note: "" });

function AdjustmentForm({ data }: { data: Data }) {
  const action = useAdminAction();
  const form = useForm({ date: todayIso(), reason: "opening", warehouse_id: defaultWarehouseId(data.warehouses), to_warehouse_id: "", note: "" });
  const transfer = form.values.reason === "transfer";
  const multi = hasManyWarehouses(data.warehouses);
  const inWarehouse = (m: MaterialOption) => data.warehouse_stocks[String(m.id)]?.[form.values.warehouse_id] ?? 0;
  const [rows, setRows] = useState<Row[]>([newRow(data.selected)]);
  const update = (i: number, change: Partial<Row>) => setRows(rows.map((r, idx) => (idx === i ? { ...r, ...change } : r)));
  const material = (row: Row) => data.materials.find((m) => String(m.id) === row.material_id);

  return (
    <form
      noValidate
      className="space-y-5"
      onSubmit={(e) => {
        e.preventDefault();
        action.mutate(
          {
            path: "/admin/material-adjustments",
            body: { ...form.values, items: rows.filter((r) => r.material_id).map(({ key, ...r }) => r) },
          },
          { onError: (error) => form.setErrors(error.errors) },
        );
      }}
    >
      <Card>
        <CardHeader title="Dokumen" description={`Nomor otomatis: ${data.code}`} />
        <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <Field label="Tanggal" required error={form.error("date")}>
            <DateInput value={form.values.date} max={todayIso()} onChange={(e) => form.set("date", e.target.value)} required />
          </Field>
          <Field label="Alasan" required error={form.error("reason")}>
            <Select value={form.values.reason} onChange={(e) => form.set("reason", e.target.value)} options={data.reasons} />
          </Field>
          <WarehouseField warehouses={data.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} label={transfer ? "Dari gudang" : "Gudang"} />
          {transfer ? (
            <WarehouseField warehouses={data.warehouses.filter((w) => String(w.id) !== form.values.warehouse_id)} value={form.values.to_warehouse_id} onChange={(v) => form.set("to_warehouse_id", v)} error={form.error("to_warehouse_id")} label="Ke gudang" />
          ) : null}
          <Field label="Catatan" error={form.error("note")}>
            <Input value={form.values.note} onChange={(e) => form.set("note", e.target.value)} maxLength={255} />
          </Field>
        </CardBody>
      </Card>

      <Card className="overflow-hidden">
        <CardHeader
          title="Bahan"
          description={
            transfer
              ? "Bahan keluar dari gudang asal dan masuk ke gudang tujuan dengan harga rata-rata yang sama."
              : "Tambah untuk stok awal atau bahan ditemukan; kurangi untuk rusak, hilang, atau terpakai. Harga per satuan hanya untuk penambahan (kosong = harga rata-rata sekarang)."
          }
          action={
            <Button type="button" size="sm" variant="secondary" onClick={() => setRows([...rows, newRow()])}>
              <Icons.plus /> Tambah Baris
            </Button>
          }
        />
        {form.error("items") ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.items?.join(" ")}</p> : null}
        <div className="divide-y divide-line">
          {rows.map((row, i) => {
            const m = material(row);
            return (
              <div key={row.key} className={cn("grid grid-cols-1 gap-3 px-4 py-3 sm:grid-cols-2 sm:items-start sm:px-5 [&>*]:min-w-0", transfer ? "lg:grid-cols-[minmax(0,1.6fr)_7rem_9.5rem_minmax(0,1fr)]" : "lg:grid-cols-[minmax(0,1.6fr)_8.5rem_7rem_9.5rem_minmax(0,1fr)]")}>
                <div>
                  <ItemPicker items={data.materials} value={row.material_id} onChange={(v) => update(i, { material_id: v })} placeholder="Pilih bahan…" label={`Bahan baris ${i + 1}`} invalid={!!rowError(form.errors, `items.${i}.material_id`)} />
                  {m ? (
                    <p className="mt-1 text-xs text-stone-500">
                      Saldo {formatQty(multi ? inWarehouse(m) : m.stock, m.unit)}
                      {multi ? " di gudang ini" : ""}
                      {m.cost !== undefined ? ` · rata-rata ${formatRupiah(m.cost)}` : ""}
                    </p>
                  ) : null}
                  {rowError(form.errors, `items.${i}.material_id`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `items.${i}.material_id`)}</p> : null}
                </div>
                <div className={transfer ? "hidden" : undefined}>
                  <Select value={row.direction} onChange={(e) => update(i, { direction: e.target.value as Row["direction"] })} options={[{ value: "in", label: "Tambah (+)" }, { value: "out", label: "Kurangi (−)" }]} aria-label="Arah" />
                </div>
                <div>
                  <NumberInput value={row.quantity} onChange={(v) => update(i, { quantity: v })} placeholder={`Jumlah${m ? ` (${m.unit})` : ""}`} aria-label="Jumlah" aria-invalid={!!rowError(form.errors, `items.${i}.quantity`)} />
                  {rowError(form.errors, `items.${i}.quantity`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `items.${i}.quantity`)}</p> : null}
                </div>
                <div>
                  <MoneyInput inputClassName="text-right" decimals={2} value={row.unit_cost} onValueChange={(v) => update(i, { unit_cost: v })} placeholder="Harga/satuan" aria-label="Harga per satuan" disabled={transfer || row.direction === "out"} />
                </div>
                <div className="flex gap-2">
                  <Input value={row.note} onChange={(e) => update(i, { note: e.target.value })} placeholder="Catatan" aria-label="Catatan baris" />
                  <Button type="button" variant="ghost" size="icon-sm" aria-label="Hapus baris" onClick={() => setRows(rows.length > 1 ? rows.filter((_, idx) => idx !== i) : [newRow()])}>
                    <Icons.trash />
                  </Button>
                </div>
              </div>
            );
          })}
        </div>
      </Card>
      <div className="flex justify-end gap-2">
        <Button asChild variant="secondary">
          <Link href="/material-adjustments">Batal</Link>
        </Button>
        <Button type="submit" variant="primary" loading={action.isPending}>
          <Icons.check /> Simpan & Terapkan
        </Button>
      </div>
    </form>
  );
}

export default function MaterialAdjustmentCreatePage() {
  return (
    <PageShell<Data> path="/admin/material-adjustments/create" back="/material-adjustments" backLabel="Penyesuaian Bahan" title={() => "Penyesuaian Bahan"} summary={() => "Saldo dan harga rata-rata bahan langsung diperbarui saat disimpan."}>
      {(data) => <AdjustmentForm data={data} />}
    </PageShell>
  );
}
