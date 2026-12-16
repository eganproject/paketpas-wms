"use client";

import Link from "next/link";
import { useMemo, useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { DateInput, Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatRupiah, todayIso } from "@/lib/format";
import { WarehouseField, defaultWarehouseId, hasManyWarehouses } from "@/components/domain/warehouse";
import { ItemPicker } from "./item-picker";
import { NumberInput, TotalRow, formatQty, num, rowError } from "./kit";
import type { ProductionFormData } from "./types";

interface OutputLine {
  key: number;
  product_id: string;
  planned_quantity: string;
}

interface MaterialLine {
  key: number;
  material_id: string;
  planned_quantity: string;
}

let nextKey = 1;

/** Kebutuhan bahan dari resep untuk semua barang jadi. */
function fromBoms(data: ProductionFormData, outputs: OutputLine[]): MaterialLine[] {
  const need = new Map<string, number>();
  for (const output of outputs) {
    const bom = data.boms.find((b) => String(b.product_id) === output.product_id);
    if (!bom) continue;
    const factor = num(output.planned_quantity) / Math.max(1, bom.output_quantity);
    for (const item of bom.items) {
      const key = String(item.material_id);
      need.set(key, (need.get(key) ?? 0) + num(item.quantity) * factor);
    }
  }
  return [...need.entries()].map(([material_id, qty]) => ({ key: nextKey++, material_id, planned_quantity: String(Math.round(qty * 1000) / 1000) }));
}

export function ProductionForm({ data, product }: { data: ProductionFormData; product?: string }) {
  const order = data.order;
  const action = useAdminAction();
  const form = useForm({
    warehouse_id: order?.warehouse_id ? String(order.warehouse_id) : defaultWarehouseId(data.warehouses),
    date: order?.date?.slice(0, 10) ?? todayIso(),
    target_date: order?.target_date?.slice(0, 10) ?? "",
    note: order?.note ?? "",
  });
  const multi = hasManyWarehouses(data.warehouses);
  const stockOf = (id: string) => data.warehouse_stocks[id]?.[form.values.warehouse_id] ?? 0;
  const [outputs, setOutputs] = useState<OutputLine[]>(() =>
    order?.outputs?.length
      ? order.outputs.map((o) => ({ key: nextKey++, product_id: String(o.product_id), planned_quantity: String(o.planned_quantity) }))
      : [{ key: nextKey++, product_id: product ?? "", planned_quantity: "" }],
  );
  // Selama bahan belum diubah manual, daftar bahan mengikuti resep.
  const [manual, setManual] = useState(!!order);
  const [materials, setMaterials] = useState<MaterialLine[]>(() =>
    order?.materials?.length ? order.materials.map((m) => ({ key: nextKey++, material_id: String(m.material_id), planned_quantity: String(m.planned_quantity) })) : [],
  );
  const computed = useMemo(() => fromBoms(data, outputs), [data, outputs]);
  const lines = manual ? materials : computed;
  const materialMap = new Map(data.materials.map((m) => [String(m.id), m]));
  const withoutBom = outputs.filter((o) => o.product_id && !data.boms.some((b) => String(b.product_id) === o.product_id));
  const showCost = data.materials.some((m) => m.cost !== undefined);
  const estimate = lines.reduce((sum, line) => sum + num(line.planned_quantity) * num(materialMap.get(line.material_id)?.cost), 0);

  const editMaterials = (next: MaterialLine[]) => {
    setManual(true);
    setMaterials(next);
  };
  const updateMaterial = (key: number, patch: Partial<MaterialLine>) => editMaterials(lines.map((line) => (line.key === key ? { ...line, ...patch } : line)));
  const updateOutput = (key: number, patch: Partial<OutputLine>) => setOutputs((rows) => rows.map((row) => (row.key === key ? { ...row, ...patch } : row)));

  return (
    <form
      noValidate
      className="grid grid-cols-1 gap-5 lg:grid-cols-3"
      onSubmit={(e) => {
        e.preventDefault();
        action.mutate(
          {
            method: order ? "PUT" : "POST",
            path: order ? `/admin/production-orders/${order.id}` : "/admin/production-orders",
            body: {
              ...form.values,
              outputs: outputs.filter((o) => o.product_id || o.planned_quantity).map(({ product_id, planned_quantity }) => ({ product_id, planned_quantity })),
              materials: lines.filter((m) => m.material_id || m.planned_quantity).map(({ material_id, planned_quantity }) => ({ material_id, planned_quantity })),
            },
          },
          { onError: (error) => form.setErrors(error.errors) },
        );
      }}
    >
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Rencana Produksi" description={`Nomor: ${data.code}`} />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Tanggal" required error={form.error("date")}>
              <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} required />
            </Field>
            <Field label="Target selesai" error={form.error("target_date")}>
              <DateInput value={form.values.target_date} min={form.values.date} onChange={(e) => form.set("target_date", e.target.value)} />
            </Field>
            <WarehouseField warehouses={data.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} label="Gudang produksi" hint="Bahan diambil dari gudang ini dan hasil masuk ke sini." className="sm:col-span-2" />
            <Field label="Catatan" className="sm:col-span-2" hint="Mis. nama penjahit atau vendor maklon." error={form.error("note")}>
              <Input value={form.values.note} onChange={(e) => form.set("note", e.target.value)} maxLength={1000} />
            </Field>
          </CardBody>
        </Card>

        <Card className="overflow-hidden">
          <CardHeader title="Barang yang Dibuat" />
          {form.errors.outputs ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.outputs.join(" ")}</p> : null}
          <div className="divide-y divide-line">
            {outputs.map((line, index) => (
              <div key={line.key} className="grid grid-cols-1 items-start gap-3 px-4 py-3 sm:grid-cols-12 sm:px-5">
                <div className="sm:col-span-7">
                  <ItemPicker items={data.products} value={line.product_id} onChange={(id) => updateOutput(line.key, { product_id: id })} placeholder="Pilih barang jadi…" label={`Barang ${index + 1}`} invalid={!!rowError(form.errors, `outputs.${index}.product_id`)} />
                  {rowError(form.errors, `outputs.${index}.product_id`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `outputs.${index}.product_id`)}</p> : null}
                </div>
                <div className="sm:col-span-4">
                  <div className="flex items-center gap-2">
                    <NumberInput value={line.planned_quantity} step="1" min={1} onChange={(v) => updateOutput(line.key, { planned_quantity: v })} aria-label={`Rencana ${index + 1}`} placeholder="Jumlah" />
                    <span className="w-10 shrink-0 text-sm text-stone-500">pcs</span>
                  </div>
                  {rowError(form.errors, `outputs.${index}.planned_quantity`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `outputs.${index}.planned_quantity`)}</p> : null}
                </div>
                <div className="flex justify-end sm:col-span-1">
                  <Button type="button" variant="ghost" size="sm" aria-label="Hapus baris" onClick={() => setOutputs((rows) => (rows.length > 1 ? rows.filter((row) => row.key !== line.key) : rows))}>
                    <Icons.trash />
                  </Button>
                </div>
              </div>
            ))}
          </div>
          <div className="border-t border-line px-4 py-3 sm:px-5">
            <Button type="button" variant="secondary" size="sm" onClick={() => setOutputs((rows) => [...rows, { key: nextKey++, product_id: "", planned_quantity: "" }])}>
              <Icons.plus /> Tambah Barang
            </Button>
          </div>
        </Card>

        <Card className="overflow-hidden">
          <CardHeader
            title="Kebutuhan Bahan"
            description={manual ? "Diubah manual. Bahan ini yang akan dikeluarkan saat produksi dimulai." : "Dihitung otomatis dari resep."}
            action={
              manual ? (
                <Button type="button" variant="ghost" size="sm" onClick={() => setManual(false)}>
                  <Icons.refresh /> Hitung ulang dari resep
                </Button>
              ) : null
            }
          />
          {withoutBom.length ? (
            <p className="mx-5 mt-3 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
              {withoutBom.length} barang belum punya resep. Tambahkan bahannya manual di bawah, atau buat resepnya dulu.
            </p>
          ) : null}
          <div className="divide-y divide-line">
            {lines.map((line, index) => {
              const material = materialMap.get(line.material_id);
              const stock = material ? stockOf(line.material_id) : 0;
              const short = !!material && stock < num(line.planned_quantity);
              return (
                <div key={line.key} className="grid grid-cols-1 items-start gap-3 px-4 py-3 sm:grid-cols-12 sm:px-5">
                  <div className="sm:col-span-7">
                    <ItemPicker items={data.materials} value={line.material_id} onChange={(id) => updateMaterial(line.key, { material_id: id })} placeholder="Pilih bahan…" label={`Bahan ${index + 1}`} invalid={!!rowError(form.errors, `materials.${index}.material_id`)} />
                    {material ? (
                      <p className={short ? "mt-1 text-xs font-medium text-red-600" : "mt-1 text-xs text-stone-500"}>
                        Stok {formatQty(stock, material.unit)}
                        {multi ? " di gudang ini" : ""}
                        {short ? " · kurang" : ""}
                      </p>
                    ) : null}
                  </div>
                  <div className="sm:col-span-4">
                    <div className="flex items-center gap-2">
                      <NumberInput value={line.planned_quantity} onChange={(v) => updateMaterial(line.key, { planned_quantity: v })} aria-label={`Jumlah bahan ${index + 1}`} />
                      <span className="w-10 shrink-0 text-sm text-stone-500">{material?.unit ?? ""}</span>
                    </div>
                    {rowError(form.errors, `materials.${index}.planned_quantity`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `materials.${index}.planned_quantity`)}</p> : null}
                  </div>
                  <div className="flex justify-end sm:col-span-1">
                    <Button type="button" variant="ghost" size="sm" aria-label="Hapus baris" onClick={() => editMaterials(lines.filter((row) => row.key !== line.key))}>
                      <Icons.trash />
                    </Button>
                  </div>
                </div>
              );
            })}
            {!lines.length ? <p className="p-6 text-center text-sm text-stone-500">Pilih barang yang punya resep, atau tambah bahan manual.</p> : null}
          </div>
          <div className="border-t border-line px-4 py-3 sm:px-5">
            <Button type="button" variant="secondary" size="sm" onClick={() => editMaterials([...lines, { key: nextKey++, material_id: "", planned_quantity: "" }])}>
              <Icons.plus /> Tambah Bahan
            </Button>
          </div>
        </Card>
      </div>
      <div className="space-y-5 lg:self-start">
        {showCost ? (
          <Card>
            <CardHeader title="Perkiraan Biaya Bahan" description="Dari HPP rata-rata bahan saat ini." />
            <CardBody>
              <TotalRow label="Bahan" value={formatRupiah(estimate)} strong />
            </CardBody>
          </Card>
        ) : null}
        <div className="flex gap-2">
          <Button type="submit" variant="primary" className="flex-1" loading={action.isPending}>
            <Icons.check /> Simpan Rencana
          </Button>
          <Button asChild variant="secondary" className="flex-1">
            <Link href={order ? `/production-orders/detail?id=${order.id}` : "/production-orders"}>Batal</Link>
          </Button>
        </div>
      </div>
    </form>
  );
}
