"use client";

import Link from "next/link";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { DateInput } from "@/components/ui/input";
import { NumberInput, PageShell, formatQty, num, rowError } from "@/components/manufacturing/kit";
import { MoneyInput } from "@/components/ui/money-input";
import type { ProductionOrderRow } from "@/components/manufacturing/types";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { useQueryState } from "@/hooks/use-query-state";
import { todayIso } from "@/lib/format";

function CompleteForm({ order, suggested }: { order: ProductionOrderRow; suggested: number }) {
  const action = useAdminAction();
  const form = useForm({ date: todayIso(), extra_cost: suggested ? String(suggested) : "" });
  const [outputs, setOutputs] = useState<Record<number, { good_quantity: string; reject_quantity: string }>>(() =>
    Object.fromEntries((order.outputs ?? []).map((o) => [o.id, { good_quantity: String(o.planned_quantity), reject_quantity: "0" }])),
  );
  const [materials, setMaterials] = useState<Record<number, { returned_quantity: string; scrap_quantity: string }>>(() =>
    Object.fromEntries((order.materials ?? []).map((m) => [m.id, { returned_quantity: "0", scrap_quantity: "0" }])),
  );

  return (
    <form
      noValidate
      className="grid grid-cols-1 gap-5 lg:grid-cols-3"
      onSubmit={(e) => {
        e.preventDefault();
        action.mutate({ path: `/admin/production-orders/${order.id}/complete`, body: { ...form.values, outputs, materials } }, { onError: (error) => form.setErrors(error.errors) });
      }}
    >
      <div className="space-y-5 lg:col-span-2">
        <Card className="overflow-hidden">
          <CardHeader title="Hasil Produksi" description="Barang bagus masuk stok jual. Reject masuk Stok Karantina tanpa nilai (biaya ditanggung barang bagus)." />
          {form.errors.outputs ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.outputs.join(" ")}</p> : null}
          <div className="divide-y divide-line">
            {(order.outputs ?? []).map((o) => (
              <div key={o.id} className="grid grid-cols-1 items-start gap-3 px-4 py-3 sm:grid-cols-12 sm:px-5">
                <div className="sm:col-span-6">
                  <p className="font-medium text-ink">{o.product?.name}</p>
                  <p className="text-xs text-stone-500">Rencana {formatQty(o.planned_quantity, "pcs")}</p>
                </div>
                <Field label="Bagus" className="sm:col-span-3" error={rowError(form.errors, `outputs.${o.id}.good_quantity`)}>
                  <NumberInput step="1" value={outputs[o.id]?.good_quantity ?? ""} onChange={(v) => setOutputs({ ...outputs, [o.id]: { ...outputs[o.id], good_quantity: v } })} />
                </Field>
                <Field label="Reject" className="sm:col-span-3" error={rowError(form.errors, `outputs.${o.id}.reject_quantity`)}>
                  <NumberInput step="1" value={outputs[o.id]?.reject_quantity ?? ""} onChange={(v) => setOutputs({ ...outputs, [o.id]: { ...outputs[o.id], reject_quantity: v } })} />
                </Field>
              </div>
            ))}
          </div>
        </Card>
        <Card className="overflow-hidden">
          <CardHeader title="Sisa Bahan" description="Kembali = sisa yang masih bisa dipakai, masuk stok bahan lagi. Scrap = potongan/sisa terbuang, dicatat sebagai bahan terpakai." />
          {form.errors.materials ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.materials.join(" ")}</p> : null}
          <div className="divide-y divide-line">
            {(order.materials ?? []).map((m) => {
              const line = materials[m.id] ?? { returned_quantity: "", scrap_quantity: "" };
              const over = num(line.returned_quantity) + num(line.scrap_quantity) > num(m.issued_quantity) + 0.0005;
              return (
                <div key={m.id} className="grid grid-cols-1 items-start gap-3 px-4 py-3 sm:grid-cols-12 sm:px-5">
                  <div className="sm:col-span-6">
                    <p className="font-medium text-ink">{m.material?.name}</p>
                    <p className={over ? "text-xs font-medium text-red-600" : "text-xs text-stone-500"}>
                      Keluar {formatQty(m.issued_quantity, m.material?.unit)} · terpakai {formatQty(Math.max(0, num(m.issued_quantity) - num(line.returned_quantity)), m.material?.unit)}
                      {over ? " · kembali + scrap melebihi yang keluar" : ""}
                    </p>
                  </div>
                  <Field label="Kembali" className="sm:col-span-3" error={rowError(form.errors, `materials.${m.id}.returned_quantity`)}>
                    <NumberInput value={line.returned_quantity} onChange={(v) => setMaterials({ ...materials, [m.id]: { ...line, returned_quantity: v } })} />
                  </Field>
                  <Field label="Scrap" className="sm:col-span-3" error={rowError(form.errors, `materials.${m.id}.scrap_quantity`)}>
                    <NumberInput value={line.scrap_quantity} onChange={(v) => setMaterials({ ...materials, [m.id]: { ...line, scrap_quantity: v } })} />
                  </Field>
                </div>
              );
            })}
          </div>
        </Card>
      </div>
      <div className="space-y-5 lg:self-start">
        <Card>
          <CardHeader title="Selesai" />
          <CardBody className="space-y-3">
            <Field label="Tanggal selesai" required error={form.error("date")}>
              <DateInput value={form.values.date} max={todayIso()} onChange={(e) => form.set("date", e.target.value)} />
            </Field>
            <Field label="Biaya tambahan" hint={suggested ? "Saran dari resep (biaya lain/pcs × rencana). Ongkos jahit, sablon, dll." : "Ongkos jahit, sablon, dll. Masuk HPP hasil."} error={form.error("extra_cost")}>
              <MoneyInput inputClassName="text-right" value={form.values.extra_cost} onValueChange={(v) => form.set("extra_cost", v)} placeholder="0" />
            </Field>
          </CardBody>
        </Card>
        <div className="flex gap-2">
          <Button type="submit" variant="primary" className="flex-1" loading={action.isPending}>
            <Icons.check /> Selesaikan
          </Button>
          <Button asChild variant="secondary" className="flex-1">
            <Link href={`/production-orders/detail?id=${order.id}`}>Batal</Link>
          </Button>
        </div>
      </div>
    </form>
  );
}

export default function ProductionCompletePage() {
  const { id } = useQueryState();
  return (
    <PageShell<{ order: ProductionOrderRow; suggested_extra_cost?: number }> path={id ? `/admin/production-orders/${id}/complete` : null} back={`/production-orders/detail?id=${id}`} backLabel="Detail Produksi" title={(d) => (d ? `Selesaikan ${d.order.code}` : "Selesaikan Produksi")}>
      {(d) => <CompleteForm order={d.order} suggested={d.suggested_extra_cost ?? 0} />}
    </PageShell>
  );
}
