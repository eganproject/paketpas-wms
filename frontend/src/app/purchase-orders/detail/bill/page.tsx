"use client";

import Link from "next/link";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { DateInput, Input } from "@/components/ui/input";
import { NumberInput, PageShell, TotalRow, formatQty, num } from "@/components/manufacturing/kit";
import { MoneyInput } from "@/components/ui/money-input";
import type { PurchaseOrderRow } from "@/components/manufacturing/types";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { useQueryState } from "@/hooks/use-query-state";
import { formatRupiah, todayIso } from "@/lib/format";

function BillForm({ order, code }: { order: PurchaseOrderRow; code: string }) {
  const action = useAdminAction();
  const form = useForm({ invoice_number: "", date: todayIso(), due_date: "", shipping_cost: "", tax: "", discount: "", note: "" });
  const open = (order.items ?? []).filter((item) => item.unbilled_quantity > 0);
  const [qty, setQty] = useState<Record<number, string>>(() => Object.fromEntries(open.map((item) => [item.id, String(item.unbilled_quantity)])));
  const subtotal = open.reduce((sum, item) => sum + num(qty[item.id]) * num(item.unit_price), 0);
  const total = subtotal + num(form.values.shipping_cost) + num(form.values.tax) - num(form.values.discount);

  return (
    <form
      noValidate
      className="grid grid-cols-1 gap-5 lg:grid-cols-3"
      onSubmit={(e) => {
        e.preventDefault();
        action.mutate({ path: `/admin/purchase-orders/${order.id}/bill`, body: { ...form.values, items: qty } }, { onError: (error) => form.setErrors(error.errors) });
      }}
    >
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Tagihan" description={`Nomor: ${code}`} />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <Field label="No. faktur pemasok" error={form.error("invoice_number")}>
              <Input value={form.values.invoice_number} onChange={(e) => form.set("invoice_number", e.target.value)} maxLength={100} />
            </Field>
            <Field label="Tanggal tagihan" required error={form.error("date")}>
              <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} required />
            </Field>
            <Field label="Jatuh tempo" error={form.error("due_date")}>
              <DateInput value={form.values.due_date} min={form.values.date} onChange={(e) => form.set("due_date", e.target.value)} />
            </Field>
          </CardBody>
        </Card>
        <Card className="overflow-hidden">
          <CardHeader title="Barang ditagih" description="Hanya barang yang sudah diterima dan belum ditagih, dengan harga PO." />
          {form.errors.items ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.items.join(" ")}</p> : null}
          <div className="divide-y divide-line">
            {open.map((item) => (
              <div key={item.id} className="grid grid-cols-1 items-center gap-3 px-4 py-3 sm:grid-cols-12 sm:px-5">
                <div className="sm:col-span-6">
                  <p className="font-medium text-ink">{item.item_name}</p>
                  <p className="text-xs text-stone-500">
                    Belum ditagih {formatQty(item.unbilled_quantity, item.unit)} · {formatRupiah(item.unit_price)}/{item.unit}
                  </p>
                </div>
                <div className="sm:col-span-3">
                  <NumberInput value={qty[item.id] ?? ""} onChange={(v) => setQty({ ...qty, [item.id]: v })} aria-label={`Ditagih ${item.item_name}`} />
                </div>
                <div className="text-right tabular text-sm font-medium sm:col-span-3">{formatRupiah(num(qty[item.id]) * num(item.unit_price))}</div>
              </div>
            ))}
          </div>
        </Card>
      </div>
      <div className="space-y-5 lg:self-start">
        <Card>
          <CardHeader title="Total" />
          <CardBody className="space-y-3">
            <Field label="Ongkir & biaya lain" error={form.error("shipping_cost")}>
              <MoneyInput inputClassName="text-right" value={form.values.shipping_cost} onValueChange={(v) => form.set("shipping_cost", v)} />
            </Field>
            <Field label="Pajak (PPN)" error={form.error("tax")}>
              <MoneyInput inputClassName="text-right" value={form.values.tax} onValueChange={(v) => form.set("tax", v)} />
            </Field>
            <Field label="Diskon" error={form.error("discount")}>
              <MoneyInput inputClassName="text-right" value={form.values.discount} onValueChange={(v) => form.set("discount", v)} />
            </Field>
            <Field label="Catatan" error={form.error("note")}>
              <Input value={form.values.note} onChange={(e) => form.set("note", e.target.value)} maxLength={255} />
            </Field>
            <div>
              <TotalRow label="Subtotal barang" value={formatRupiah(subtotal)} />
              <TotalRow label="Total tagihan" value={formatRupiah(total)} strong />
            </div>
          </CardBody>
        </Card>
        <div className="flex gap-2">
          <Button type="submit" variant="primary" className="flex-1" loading={action.isPending}>
            <Icons.check /> Simpan Tagihan
          </Button>
          <Button asChild variant="secondary" className="flex-1">
            <Link href={`/purchase-orders/detail?id=${order.id}`}>Batal</Link>
          </Button>
        </div>
      </div>
    </form>
  );
}

export default function PurchaseBillCreatePage() {
  const { id } = useQueryState();
  return (
    <PageShell<{ order: PurchaseOrderRow; code: string }> path={id ? `/admin/purchase-orders/${id}/bill` : null} back={`/purchase-orders/detail?id=${id}`} backLabel="Detail PO" title={(d) => (d ? `Tagihan ${d.order.code}` : "Catat Tagihan")} summary={(d) => d.order.supplier?.name ?? ""}>
      {(d) => <BillForm order={d.order} code={d.code} />}
    </PageShell>
  );
}
