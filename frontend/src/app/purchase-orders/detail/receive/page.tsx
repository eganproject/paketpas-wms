"use client";

import Link from "next/link";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { DateInput, Input } from "@/components/ui/input";
import { NumberInput, PageShell, formatQty } from "@/components/manufacturing/kit";
import type { PurchaseOrderRow } from "@/components/manufacturing/types";
import { WarehouseField, defaultWarehouseId, type WarehouseOption } from "@/components/domain/warehouse";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { useQueryState } from "@/hooks/use-query-state";
import { todayIso } from "@/lib/format";

function ReceiveForm({ order, warehouses }: { order: PurchaseOrderRow; warehouses: WarehouseOption[] }) {
  const action = useAdminAction();
  const form = useForm({ date: todayIso(), delivery_note: "", note: "", warehouse_id: order.warehouse_id ? String(order.warehouse_id) : defaultWarehouseId(warehouses) });
  const open = (order.items ?? []).filter((item) => item.remaining_quantity > 0);
  const [qty, setQty] = useState<Record<number, string>>(() => Object.fromEntries(open.map((item) => [item.id, String(item.remaining_quantity)])));

  return (
    <form
      noValidate
      className="space-y-5"
      onSubmit={(e) => {
        e.preventDefault();
        action.mutate({ path: `/admin/purchase-orders/${order.id}/receive`, body: { ...form.values, items: qty } }, { onError: (error) => form.setErrors(error.errors) });
      }}
    >
      <Card>
        <CardHeader title="Penerimaan" description="Stok langsung bertambah saat disimpan. Isi 0 untuk barang yang belum datang." />
        <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <Field label="Tanggal terima" required error={form.error("date")}>
            <DateInput value={form.values.date} max={todayIso()} onChange={(e) => form.set("date", e.target.value)} required />
          </Field>
          <Field label="No. surat jalan" error={form.error("delivery_note")}>
            <Input value={form.values.delivery_note} onChange={(e) => form.set("delivery_note", e.target.value)} maxLength={100} />
          </Field>
          <Field label="Catatan" error={form.error("note")}>
            <Input value={form.values.note} onChange={(e) => form.set("note", e.target.value)} maxLength={255} />
          </Field>
          <WarehouseField warehouses={warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} label="Masuk ke gudang" />
        </CardBody>
      </Card>
      <Card className="overflow-hidden">
        <CardHeader title="Jumlah diterima" />
        {form.errors.items ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.items.join(" ")}</p> : null}
        <div className="divide-y divide-line">
          {open.map((item) => (
            <div key={item.id} className="grid grid-cols-1 items-center gap-3 px-4 py-3 sm:grid-cols-12 sm:px-5">
              <div className="sm:col-span-6">
                <p className="font-medium text-ink">{item.item_name}</p>
                <p className="text-xs text-stone-500">
                  <Badge tone={item.item_type === "material" ? "purple" : "info"}>{item.item_type === "material" ? "Bahan baku" : "Barang jadi"}</Badge> Dipesan {formatQty(item.quantity, item.unit)} · sudah diterima {formatQty(item.received_quantity)} · sisa{" "}
                  <span className="font-medium text-ink">{formatQty(item.remaining_quantity, item.unit)}</span>
                </p>
              </div>
              <div className="sm:col-span-3 sm:col-start-10">
                <NumberInput value={qty[item.id] ?? ""} onChange={(v) => setQty({ ...qty, [item.id]: v })} step={item.item_type === "product" ? "1" : "any"} aria-label={`Diterima ${item.item_name}`} />
              </div>
            </div>
          ))}
        </div>
      </Card>
      <div className="flex justify-end gap-2">
        <Button asChild variant="secondary">
          <Link href={`/purchase-orders/detail?id=${order.id}`}>Batal</Link>
        </Button>
        <Button type="submit" variant="primary" loading={action.isPending}>
          <Icons.packageCheck /> Simpan Penerimaan
        </Button>
      </div>
    </form>
  );
}

export default function PurchaseReceivePage() {
  const { id } = useQueryState();
  return (
    <PageShell<{ order: PurchaseOrderRow; warehouses: WarehouseOption[] }> path={id ? `/admin/purchase-orders/${id}/receive` : null} back={`/purchase-orders/detail?id=${id}`} backLabel="Detail PO" title={(d) => (d ? `Terima Barang ${d.order.code}` : "Terima Barang")} summary={(d) => d.order.supplier?.name ?? ""}>
      {(d) => <ReceiveForm order={d.order} warehouses={d.warehouses} />}
    </PageShell>
  );
}
