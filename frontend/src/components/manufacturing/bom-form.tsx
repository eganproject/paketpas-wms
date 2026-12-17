"use client";

import Link from "next/link";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatRupiah } from "@/lib/format";
import { ItemPicker } from "./item-picker";
import { NumberInput, TotalRow, num, rowError } from "./kit";
import { MoneyInput } from "@/components/ui/money-input";
import type { BomFormData } from "./types";

interface Line {
  key: number;
  material_id: string;
  quantity: string;
}

let nextKey = 1;

export function BomForm({ data }: { data: BomFormData }) {
  const bom = data.bom;
  const action = useAdminAction();
  const form = useForm({
    product_id: String(bom?.product_id ?? data.selected ?? ""),
    output_quantity: String(bom?.output_quantity ?? 1),
    extra_cost: String(bom?.extra_cost ?? ""),
    note: bom?.note ?? "",
  });
  const [lines, setLines] = useState<Line[]>(() =>
    bom?.items?.length ? bom.items.map((item) => ({ key: nextKey++, material_id: String(item.material_id), quantity: String(item.quantity) })) : [{ key: nextKey++, material_id: "", quantity: "" }],
  );
  const materials = new Map(data.materials.map((m) => [String(m.id), m]));
  const output = Math.max(1, num(form.values.output_quantity));
  const showCost = data.materials.some((m) => m.cost !== undefined);
  const materialCost = lines.reduce((sum, line) => sum + num(line.quantity) * num(materials.get(line.material_id)?.cost), 0);
  const unitCost = materialCost / output + num(form.values.extra_cost);
  const products = bom?.product ? [bom.product] : data.products;

  const update = (key: number, patch: Partial<Line>) => setLines((rows) => rows.map((row) => (row.key === key ? { ...row, ...patch } : row)));

  return (
    <form
      noValidate
      className="grid grid-cols-1 gap-5 lg:grid-cols-3"
      onSubmit={(e) => {
        e.preventDefault();
        const items = lines.filter((line) => line.material_id || line.quantity).map(({ material_id, quantity }) => ({ material_id, quantity }));
        action.mutate(
          { method: bom ? "PUT" : "POST", path: bom ? `/admin/boms/${bom.id}` : "/admin/boms", body: { ...form.values, items } },
          { onError: (error) => form.setErrors(error.errors) },
        );
      }}
    >
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Barang Jadi" />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Barang jadi" required className="sm:col-span-2" hint={bom ? "Barang jadi resep tidak bisa diganti." : "Satu barang hanya punya satu resep."} error={form.error("product_id")}>
              {bom ? (
                <Input value={`${bom.product?.sku ?? ""} · ${bom.product?.name ?? ""}`} disabled />
              ) : (
                <ItemPicker items={products} value={form.values.product_id} onChange={(id) => form.set("product_id", id)} placeholder="Cari SKU atau nama barang…" invalid={!!form.error("product_id")} />
              )}
            </Field>
            <Field label="Resep untuk berapa pcs" required hint="Mis. 1 gulung kain jadi 12 pcs: isi 12, lalu isi bahan untuk 12 pcs." error={form.error("output_quantity")}>
              <NumberInput value={form.values.output_quantity} step="1" min={1} onChange={(v) => form.set("output_quantity", v)} />
            </Field>
            <Field label="Biaya lain per pcs" hint="Ongkos jahit, sablon, dll. Dipakai sebagai saran saat produksi selesai." error={form.error("extra_cost")}>
              <MoneyInput inputClassName="text-right" value={form.values.extra_cost} onValueChange={(v) => form.set("extra_cost", v)} placeholder="0" />
            </Field>
            <Field label="Catatan" className="sm:col-span-2" error={form.error("note")}>
              <Input value={form.values.note} onChange={(e) => form.set("note", e.target.value)} maxLength={255} />
            </Field>
          </CardBody>
        </Card>
        <Card className="overflow-hidden">
          <CardHeader title="Bahan" description={`Kebutuhan bahan untuk ${output} pcs.`} />
          {form.errors.items ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.items.join(" ")}</p> : null}
          <div className="divide-y divide-line">
            {lines.map((line, index) => {
              const material = materials.get(line.material_id);
              return (
                <div key={line.key} className="grid grid-cols-1 items-start gap-3 px-4 py-3 sm:grid-cols-12 sm:px-5">
                  <div className="sm:col-span-7">
                    <ItemPicker items={data.materials} value={line.material_id} onChange={(id) => update(line.key, { material_id: id })} placeholder="Pilih bahan…" invalid={!!rowError(form.errors, `items.${index}.material_id`)} label={`Bahan ${index + 1}`} />
                    {rowError(form.errors, `items.${index}.material_id`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `items.${index}.material_id`)}</p> : null}
                  </div>
                  <div className="sm:col-span-4">
                    <div className="flex items-center gap-2">
                      <NumberInput value={line.quantity} onChange={(v) => update(line.key, { quantity: v })} aria-label={`Jumlah bahan ${index + 1}`} aria-invalid={!!rowError(form.errors, `items.${index}.quantity`)} />
                      <span className="w-10 shrink-0 text-sm text-stone-500">{material?.unit ?? ""}</span>
                    </div>
                    {rowError(form.errors, `items.${index}.quantity`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `items.${index}.quantity`)}</p> : null}
                  </div>
                  <div className="flex justify-end sm:col-span-1">
                    <Button type="button" variant="ghost" size="sm" aria-label="Hapus baris" onClick={() => setLines((rows) => (rows.length > 1 ? rows.filter((row) => row.key !== line.key) : rows))}>
                      <Icons.trash />
                    </Button>
                  </div>
                </div>
              );
            })}
          </div>
          <div className="border-t border-line px-4 py-3 sm:px-5">
            <Button type="button" variant="secondary" size="sm" onClick={() => setLines((rows) => [...rows, { key: nextKey++, material_id: "", quantity: "" }])}>
              <Icons.plus /> Tambah Bahan
            </Button>
          </div>
        </Card>
      </div>
      <div className="space-y-5 lg:self-start">
        {showCost ? (
          <Card>
            <CardHeader title="Perkiraan HPP" description="Dari HPP rata-rata bahan saat ini." />
            <CardBody>
              <TotalRow label={`Bahan untuk ${output} pcs`} value={formatRupiah(materialCost)} />
              <TotalRow label="Bahan per pcs" value={formatRupiah(materialCost / output)} />
              <TotalRow label="Biaya lain per pcs" value={formatRupiah(num(form.values.extra_cost))} />
              <TotalRow label="HPP standar per pcs" value={formatRupiah(unitCost)} strong />
            </CardBody>
          </Card>
        ) : null}
        <div className="flex gap-2">
          <Button type="submit" variant="primary" className="flex-1" loading={action.isPending}>
            <Icons.check /> Simpan Resep
          </Button>
          <Button asChild variant="secondary" className="flex-1">
            <Link href={bom ? `/boms/detail?id=${bom.id}` : "/boms"}>Batal</Link>
          </Button>
        </div>
      </div>
    </form>
  );
}
