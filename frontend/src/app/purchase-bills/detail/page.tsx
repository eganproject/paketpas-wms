"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { Field } from "@/components/ui/field";
import { DateInput, Input, Select } from "@/components/ui/input";
import { ActionButton, PageShell, StatusBadge, TotalRow, formatQty, type OptionRow } from "@/components/manufacturing/kit";
import { MoneyInput } from "@/components/ui/money-input";
import type { PurchaseBillRow } from "@/components/manufacturing/types";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatRupiah, todayIso } from "@/lib/format";
import { linkHref } from "@/lib/routes";

type Payment = NonNullable<PurchaseBillRow["payments"]>[number];
type Item = NonNullable<PurchaseBillRow["items"]>[number];

function PayForm({ bill, methods }: { bill: PurchaseBillRow; methods: OptionRow[] }) {
  const action = useAdminAction();
  const initial = { date: todayIso(), amount: String(bill.outstanding ?? ""), method: "transfer", reference: "", note: "" };
  const form = useForm(initial);

  return (
    <Card className="lg:self-start">
      <CardHeader title="Catat Pembayaran" description={bill.outstanding !== undefined ? `Sisa ${formatRupiah(bill.outstanding)}` : undefined} />
      <CardBody>
        <form
          noValidate
          className="space-y-3"
          onSubmit={(e) => {
            e.preventDefault();
            action.mutate(
              { path: `/admin/purchase-bills/${bill.id}/pay`, body: form.values },
              { onError: (error) => form.setErrors(error.errors), onSuccess: () => form.reset({ ...initial, amount: "" }) },
            );
          }}
        >
          <Field label="Tanggal bayar" required error={form.error("date")}>
            <DateInput value={form.values.date} max={todayIso()} onChange={(e) => form.set("date", e.target.value)} required />
          </Field>
          <Field label="Jumlah" required error={form.error("amount")}>
            <MoneyInput inputClassName="text-right" value={form.values.amount} onValueChange={(v) => form.set("amount", v)} />
          </Field>
          <Field label="Cara bayar" required error={form.error("method")}>
            <Select value={form.values.method} onChange={(e) => form.set("method", e.target.value)} options={methods} />
          </Field>
          <Field label="Referensi / no. bukti" error={form.error("reference")}>
            <Input value={form.values.reference} onChange={(e) => form.set("reference", e.target.value)} maxLength={100} />
          </Field>
          <Field label="Catatan" error={form.error("note")}>
            <Input value={form.values.note} onChange={(e) => form.set("note", e.target.value)} maxLength={255} />
          </Field>
          <Button type="submit" variant="primary" className="w-full" loading={action.isPending}>
            <Icons.check /> Simpan Pembayaran
          </Button>
        </form>
      </CardBody>
    </Card>
  );
}

export default function PurchaseBillDetailPage() {
  const { id } = useQueryState();
  return (
    <PageShell<{ bill: PurchaseBillRow; methods: OptionRow[] }>
      path={id ? `/admin/purchase-bills/${id}` : null}
      back="/purchase-bills"
      backLabel="Tagihan Pemasok"
      title={(d) =>
        d ? (
          <span className="inline-flex flex-wrap items-center gap-2">
            <span className="font-mono">{d.bill.code}</span> <StatusBadge status={d.bill.status} label={d.bill.status_label} />
            {d.bill.is_overdue ? <StatusBadge status="cancelled" label="Lewat jatuh tempo" /> : null}
          </span>
        ) : (
          "Memuat…"
        )
      }
      summary={(d) => `${d.bill.supplier?.name ?? "-"} · ${formatDate(d.bill.date)}`}
      actions={({ bill }) =>
        bill.status !== "cancelled" && !(bill.payments ?? []).some((p) => !p.voided_at) ? (
          <ActionButton ability="purchase-bills.create" path={`/admin/purchase-bills/${bill.id}/cancel`} label="Batalkan Tagihan" icon={<Icons.circleX />} danger confirm={{ title: "Batalkan tagihan ini?", description: "Barangnya kembali berstatus belum ditagih dan bisa ditagih ulang dari PO." }} />
        ) : null
      }
    >
      {({ bill, methods }) => {
        const canPay = ["unpaid", "partial"].includes(bill.status);
        return (
          <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
            <div className="space-y-5 lg:col-span-2">
              <Card className="overflow-hidden">
                <CardHeader title="Rincian" />
                <DataTable<Item>
                  rows={bill.items ?? []}
                  rowKey={(i) => i.id}
                  caption="Rincian tagihan"
                  columns={[
                    { key: "desc", header: "Barang", primary: true, cell: (i) => i.description },
                    { key: "qty", header: "Jumlah", align: "right", cell: (i) => formatQty(i.quantity) },
                    { key: "price", header: "Harga", align: "right", cell: (i) => (i.unit_price !== undefined ? formatRupiah(i.unit_price) : "-"), hideOnMobile: true },
                    { key: "amount", header: "Nilai", align: "right", cell: (i) => (i.amount !== undefined ? formatRupiah(i.amount) : "-") },
                  ]}
                />
                {bill.total !== undefined ? (
                  <div className="border-t border-line px-5 py-3">
                    <TotalRow label="Subtotal" value={formatRupiah(bill.subtotal)} />
                    {bill.shipping_cost ? <TotalRow label="Ongkir & biaya lain" value={formatRupiah(bill.shipping_cost)} /> : null}
                    {bill.tax ? <TotalRow label="Pajak" value={formatRupiah(bill.tax)} /> : null}
                    {bill.discount ? <TotalRow label="Diskon" value={`- ${formatRupiah(bill.discount)}`} /> : null}
                    <TotalRow label="Total tagihan" value={formatRupiah(bill.total)} strong />
                    <TotalRow label="Sudah dibayar" value={formatRupiah(bill.paid_amount)} />
                    <TotalRow label="Sisa" value={formatRupiah(bill.outstanding)} strong />
                  </div>
                ) : null}
              </Card>

              <Card className="overflow-hidden">
                <CardHeader title="Pembayaran" />
                <DataTable<Payment>
                  rows={bill.payments ?? []}
                  rowKey={(p) => p.id}
                  caption="Pembayaran"
                  columns={[
                    { key: "date", header: "Tanggal", primary: true, cell: (p) => <span className={p.voided_at ? "text-stone-400 line-through" : undefined}>{formatDate(p.date)}</span> },
                    { key: "method", header: "Cara", cell: (p) => p.method_label },
                    { key: "ref", header: "Referensi", cell: (p) => p.reference ?? "-", hideOnMobile: true },
                    { key: "user", header: "Oleh", cell: (p) => p.user?.name ?? "-", hideOnMobile: true },
                    { key: "amount", header: "Jumlah", align: "right", cell: (p) => (p.amount !== undefined ? <span className={p.voided_at ? "text-stone-400 line-through" : undefined}>{formatRupiah(p.amount)}</span> : "-") },
                    {
                      key: "void",
                      header: "",
                      align: "right",
                      cell: (p) =>
                        p.voided_at ? (
                          <span className="text-xs text-stone-500">Dibatalkan</span>
                        ) : (
                          <ActionButton ability="purchase-bills.pay" variant="ghost" path={`/admin/purchase-bills/${bill.id}/payments/${p.id}/void`} label="Batalkan" danger confirm={{ title: "Batalkan pembayaran ini?", description: "Sisa utang bertambah lagi dan jurnalnya dibalik." }} />
                        ),
                    },
                  ]}
                  empty={<p className="p-6 text-center text-sm text-stone-500">Belum ada pembayaran.</p>}
                />
              </Card>
            </div>
            <div className="space-y-5">
              {canPay ? (
                <Can ability="purchase-bills.pay">
                  <PayForm key={`${bill.id}-${bill.paid_amount}`} bill={bill} methods={methods} />
                </Can>
              ) : null}
              <Card className="lg:self-start">
                <CardHeader title="Keterangan" />
                <CardBody>
                  <DescriptionList
                    items={[
                      { label: "Pemasok", value: bill.supplier?.name ?? "-" },
                      { label: "PO", value: bill.order ? <Link className="text-brand-700 hover:underline" href={linkHref(`/admin/purchase-orders/${bill.order.id}`)}>{bill.order.code}</Link> : "-" },
                      { label: "No. faktur", value: bill.invoice_number ?? "-" },
                      { label: "Tanggal", value: formatDate(bill.date) },
                      { label: "Jatuh tempo", value: formatDate(bill.due_date) },
                      { label: "Catatan", value: bill.note ?? "-" },
                    ]}
                  />
                </CardBody>
              </Card>
            </div>
          </div>
        );
      }}
    </PageShell>
  );
}
