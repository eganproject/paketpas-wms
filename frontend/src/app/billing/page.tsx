"use client";

import { type FormEvent } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import {
  INVOICE_TONE,
  SUBSCRIPTION_TONE,
  UsageMeterRow,
  invoicePeriodLabel,
  planPrice,
  rupiah,
  type InvoiceData,
  type PaymentData,
  type PlanData,
  type SubscriptionData,
  type UsageRow,
} from "@/components/billing/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatDate, formatDateTime } from "@/lib/format";

interface BillingIndex {
  subscription: SubscriptionData | null;
  plan: PlanData | null;
  usage: UsageRow[];
  invoices: InvoiceData[];
  openInvoice: InvoiceData | null;
  /** Semua invoice terbuka (periode + sekali bayar), masing-masing dengan instruksinya. */
  openInvoices?: { invoice: InvoiceData; pending: PaymentData | null; instructions: BillingIndex["instructions"] }[];
  pendingPayment: PaymentData | null;
  instructions: { title: string; lines: string[]; ready: boolean } | null;
  gatewayFields: string[];
  events: { id: number; reason: string | null; created_at: string | null }[];
}

export default function BillingPage() {
  const { data, isLoading, error, refetch } = useAdminPage<BillingIndex>("/admin/billing");

  const columns: Column<InvoiceData>[] = [
    { key: "number", header: "Nomor", primary: true, cell: (i) => <span className="font-mono text-sm">{i.number}</span> },
    {
      key: "period",
      header: "Periode",
      cell: (i) => <span className="text-sm">{invoicePeriodLabel(i, formatDate)}</span>,
    },
    { key: "due", header: "Jatuh tempo", cell: (i) => <span className="text-sm">{formatDate(i.due_at)}</span> },
    { key: "total", header: "Total", align: "right", cell: (i) => <span className="text-sm tabular-nums">{rupiah(i.total)}</span> },
    { key: "status", header: "Status", cell: (i) => <Badge tone={INVOICE_TONE[i.status] ?? "neutral"}>{i.status_label ?? i.status}</Badge> },
    {
      key: "pdf",
      header: "PDF",
      align: "right",
      cell: (i) => (
        <a className="text-sm font-medium text-brand-600 hover:underline" href={`/admin/billing/invoices/${i.id}/pdf`} aria-label={`Unduh PDF ${i.number}`}>
          Unduh
        </a>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader title="Langganan Paketpas" summary="Paket, pemakaian terhadap batas paket, dan invoice. Data Anda tidak pernah dihapus karena tagihan." />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : (
        <>
          {!data.subscription ? (
            <Card>
              <EmptyState icon={Icons.calendar} title="Belum ada paket langganan" description="Akun ini tidak dibatasi paket. Hubungi admin Paketpas bila ingin memilih paket." />
            </Card>
          ) : (
            <>
              <div className="grid gap-4 lg:grid-cols-3">
                <PlanCard subscription={data.subscription} plan={data.plan} />
                <Card className="lg:col-span-2">
                  <CardHeader title="Pemakaian" />
                  <CardBody className="grid gap-4 sm:grid-cols-2">
                    {data.usage.map((row) => (
                      <UsageMeterRow key={row.metric} row={row} />
                    ))}
                  </CardBody>
                </Card>
              </div>
              {data.openInvoices
                ? data.openInvoices.map((open) => (
                    <OpenInvoice key={open.invoice.id} invoice={open.invoice} pending={open.pending} instructions={open.instructions} fields={data.gatewayFields} />
                  ))
                : data.openInvoice ? (
                    <OpenInvoice invoice={data.openInvoice} pending={data.pendingPayment} instructions={data.instructions} fields={data.gatewayFields} />
                  ) : null}
            </>
          )}

          <Card className="overflow-hidden">
            <CardHeader title="Invoice" />
            <DataTable
              rows={data.invoices}
              columns={columns}
              rowKey={(i) => i.id}
              caption="Daftar invoice"
              empty={<p className="px-5 py-6 text-sm text-stone-400">Belum ada invoice.</p>}
            />
          </Card>

          {data.events.length ? (
            <Card>
              <CardHeader title="Riwayat langganan" />
              <CardBody>
                <ol className="space-y-2 text-sm text-stone-600">
                  {data.events.map((event) => (
                    <li key={event.id} className="flex gap-2">
                      <span className="shrink-0 text-stone-400 tabular-nums">{event.created_at ? formatDateTime(event.created_at) : "—"}</span>
                      <span>· {event.reason}</span>
                    </li>
                  ))}
                </ol>
              </CardBody>
            </Card>
          ) : null}
        </>
      )}
    </div>
  );
}

function PlanCard({ subscription, plan }: { subscription: SubscriptionData; plan: PlanData | null }) {
  const { session } = useSession();
  const modules = session?.modules ?? [];
  return (
    <Card className="lg:col-span-1">
      <CardBody>
        <p className="text-xs font-medium tracking-wide text-stone-400 uppercase">Paket</p>
        <p className="mt-1 text-lg font-semibold text-ink">{plan?.name}</p>
        <p className="mt-1 text-sm text-stone-500">
          {subscription.cycle_label ?? subscription.billing_cycle} · {rupiah(planPrice(plan, subscription.billing_cycle))}
        </p>
        <div className="mt-3">
          <Badge tone={SUBSCRIPTION_TONE[subscription.status] ?? "neutral"}>{subscription.status_label ?? subscription.status}</Badge>
        </div>
        <div className="mt-4 space-y-1 text-sm text-stone-600">
          {subscription.status === "trialing" ? (
            <p>
              Uji coba sampai <strong>{subscription.trial_ends_at ? formatDate(subscription.trial_ends_at) : "—"}</strong>
            </p>
          ) : subscription.current_period_end ? (
            <p>
              Periode sampai <strong>{formatDate(subscription.current_period_end)}</strong>
            </p>
          ) : null}
          {subscription.status === "past_due" && subscription.grace_ends_at ? (
            <p className="text-amber-700">Masa tenggang sampai {formatDate(subscription.grace_ends_at)}. Setelah itu akun hanya bisa dilihat.</p>
          ) : null}
          {subscription.is_read_only ? <p className="text-red-700">Akun hanya bisa dilihat. Semua data tetap ada dan kembali bisa diubah setelah tagihan lunas.</p> : null}
          {subscription.cancel_at_period_end ? <p className="text-stone-500">Berhenti di akhir periode ini.</p> : null}
        </div>
        {modules.length > 0 ? (
          <ul className="mt-4 space-y-1 border-t border-line pt-3 text-sm" aria-label="Modul paket">
            {modules.map((module) => {
              const included = (plan?.modules ?? []).includes(module.code);
              return (
                <li key={module.code} data-billing-module={module.code} data-included={included ? "yes" : "no"} className="flex items-center gap-2">
                  {included ? <Icons.check className="size-4 text-emerald-600" /> : <Icons.close className="size-4 text-stone-400" />}
                  <span className={included ? "text-ink" : "text-stone-500"}>
                    {module.label} {included ? "termasuk paket ini" : "tidak termasuk paket ini"}
                  </span>
                </li>
              );
            })}
          </ul>
        ) : null}
      </CardBody>
    </Card>
  );
}

function OpenInvoice({
  invoice,
  pending,
  instructions,
  fields,
}: {
  invoice: InvoiceData;
  pending: PaymentData | null;
  instructions: BillingIndex["instructions"];
  fields: string[];
}) {
  const { can } = useSession();
  const form = useForm({ reference: "", note: "" });
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "POST", path: `/admin/billing/invoices/${invoice.id}/pay`, body: form.values },
      {
        onSuccess: (result) => {
          // Gateway pembayaran: Laravel mengarahkan ke halaman bayar di luar aplikasi.
          if (typeof result.redirect === "string" && /^https?:\/\//.test(result.redirect)) window.location.assign(result.redirect);
          else form.reset({ reference: "", note: "" });
        },
        onError: (e) => form.setErrors(e.errors),
      },
    );
  };

  return (
    <section className="rounded-2xl border border-amber-200 bg-amber-50 p-5" aria-label="Invoice belum dibayar">
      <p className="text-sm font-semibold text-amber-900">
        Invoice {invoice.number}: {rupiah(invoice.total)}, jatuh tempo {formatDate(invoice.due_at)}
      </p>
      {instructions ? (
        <ul className="mt-2 space-y-0.5 text-sm text-amber-900">
          {instructions.lines.map((line, index) => (
            <li key={index}>{line}</li>
          ))}
        </ul>
      ) : null}
      {pending ? (
        <p className="mt-3 text-sm text-amber-800">Konfirmasi transfer (ref. {pending.reference || "-"}) sedang diperiksa admin Paketpas.</p>
      ) : instructions?.ready && can("billing.pay") ? (
        <form onSubmit={submit} noValidate className="mt-4 grid gap-3 sm:grid-cols-3">
          {fields.includes("reference") ? (
            <Field label="No. referensi transfer" error={form.error("reference")} required>
              <Input value={form.values.reference} maxLength={120} onChange={(e) => form.set("reference", e.target.value)} className="bg-white" />
            </Field>
          ) : null}
          {fields.includes("note") ? (
            <Field label="Catatan" error={form.error("note")}>
              <Input value={form.values.note} maxLength={500} onChange={(e) => form.set("note", e.target.value)} className="bg-white" />
            </Field>
          ) : null}
          <div className="flex items-end">
            <Button type="submit" loading={action.isPending}>
              <Icons.check /> {fields.length === 0 ? "Bayar" : "Kirim konfirmasi"}
            </Button>
          </div>
        </form>
      ) : null}
    </section>
  );
}
