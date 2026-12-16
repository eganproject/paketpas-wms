"use client";

import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { SUBSCRIPTION_TONE, rupiah, type InvoiceData, type PaymentData, type PlanData, type SubscriptionData, type UsageRow } from "@/components/billing/shared";
import { OpenInvoiceActions, PendingPaymentActions, PlanChangeForm, SubscriptionActions } from "@/components/platform/billing-actions";
import type { TenantData } from "@/components/platform/tenant-forms";
import { Alert, EmptyState, ErrorState, PageSkeleton, Skeleton } from "@/components/ui/feedback";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { FilterChips } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";

interface PlatformBilling {
  tenants: TenantData[];
  subscriptions: Record<string, SubscriptionData> | SubscriptionData[];
  warnings: Record<string, UsageRow[]> | UsageRow[][];
  pending: PaymentData[];
  openInvoices: InvoiceData[];
  plans: PlanData[];
  tenantNames: Record<string, string> | string[];
  schedulerEnabled?: boolean;
}

/** Koleksi ber-kunci dari Laravel: objek, atau array kosong bila tidak ada isinya. */
function keyed<T>(value: Record<string, T> | T[] | undefined, key: number): T | undefined {
  if (!value || Array.isArray(value)) return undefined;
  return value[String(key)];
}

export default function PlatformBillingPage() {
  const { get, update, open } = useQueryState();
  const { session } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<PlatformBilling>("/admin/platform/billing");
  const setOpen = (id: number | null) => update({ buka: id }, { resetPage: false, replace: false });

  if (session && !session.user.is_platform_admin) {
    return <EmptyState icon={Icons.lock} title="Khusus admin platform" description="Halaman ini hanya untuk admin platform Paketpas." />;
  }

  const sub = (tenantId: number) => keyed(data?.subscriptions, tenantId);
  const tenantName = (tenantId: number) => keyed(data?.tenantNames, tenantId) ?? `Tenant ${tenantId}`;
  const tenants = data?.tenants ?? [];
  const statusFilter = get("status");
  const counts = tenants.reduce<Record<string, number>>((acc, t) => {
    const status = sub(t.id)?.status ?? "none";
    acc[status] = (acc[status] ?? 0) + 1;
    return acc;
  }, {});
  const visible = statusFilter ? tenants.filter((t) => (sub(t.id)?.status ?? "none") === statusFilter) : tenants;
  const current = tenants.find((t) => String(t.id) === open);
  const currentSub = current ? sub(current.id) : undefined;

  const tenantColumns: Column<TenantData>[] = [
    { key: "name", header: "Klien", primary: true, cell: (t) => <span className="text-sm font-medium text-ink">{t.name}</span> },
    {
      key: "plan",
      header: "Paket",
      cell: (t) => {
        const s = sub(t.id);
        return <span className="text-sm">{s ? `${s.plan?.name ?? "—"} · ${s.cycle_label ?? ""}` : "Tanpa paket (tidak dibatasi)"}</span>;
      },
    },
    {
      key: "status",
      header: "Status",
      cell: (t) => {
        const s = sub(t.id);
        if (!s) return null;
        return (
          <div>
            <Badge tone={SUBSCRIPTION_TONE[s.status] ?? "neutral"}>{s.status_label ?? s.status}</Badge>
            {s.cancel_at_period_end ? <p className="mt-1 text-xs text-stone-400">berhenti di akhir periode</p> : null}
          </div>
        );
      },
    },
    { key: "until", header: "Sampai", cell: (t) => <span className="text-sm">{sub(t.id)?.paid_through ? formatDate(sub(t.id)?.paid_through) : ""}</span> },
    {
      key: "warnings",
      header: "Peringatan",
      cell: (t) => (
        <div className="text-xs text-amber-700">
          {(keyed(data?.warnings, t.id) ?? []).map((w) => (
            <div key={w.metric}>
              {w.label} {w.used}/{w.limit}
            </div>
          ))}
        </div>
      ),
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (t) => (
        <Button variant="secondary" size="sm" onClick={(e) => (e.stopPropagation(), setOpen(t.id))} aria-label={`Kelola langganan ${t.name}`}>
          Kelola
        </Button>
      ),
    },
  ];

  const pendingColumns: Column<PaymentData>[] = [
    {
      key: "who",
      header: "Klien · Invoice",
      primary: true,
      cell: (p) => (
        <div className="text-sm">
          <p className="font-medium text-ink">
            {tenantName(p.tenant_id)} · {p.invoice?.number}
          </p>
          <p className="text-stone-500">
            {rupiah(p.amount)} · ref. {p.reference || "-"} · {p.created_at ? formatDateTime(p.created_at) : ""}
          </p>
          {p.note ? <p className="text-xs text-stone-400">{p.note}</p> : null}
        </div>
      ),
    },
    { key: "actions", header: <span className="sr-only">Aksi</span>, align: "right", cell: (p) => <PendingPaymentActions payment={p} /> },
  ];

  const invoiceColumns: Column<InvoiceData>[] = [
    {
      key: "number",
      header: "Nomor",
      primary: true,
      cell: (i) => (
        <span className="flex flex-wrap items-center gap-1.5">
          <a className="font-mono text-sm hover:underline" href={`/admin/platform/billing/invoices/${i.id}/pdf`} aria-label={`Unduh PDF ${i.number}`}>
            {i.number}
          </a>
          {i.kind === "one_time" ? <Badge tone="info">Sekali bayar</Badge> : null}
        </span>
      ),
    },
    { key: "tenant", header: "Klien", cell: (i) => <span className="text-sm">{tenantName(i.tenant_id)}</span> },
    { key: "due", header: "Jatuh tempo", cell: (i) => <span className="text-sm">{formatDate(i.due_at)}</span> },
    { key: "total", header: "Total", align: "right", cell: (i) => <span className="text-sm tabular-nums">{rupiah(i.total)}</span> },
    { key: "actions", header: <span className="sr-only">Aksi</span>, align: "right", cell: (i) => <OpenInvoiceActions invoice={i} /> },
  ];

  const openTotal = (data?.openInvoices ?? []).reduce((sum, i) => sum + Number(i.total ?? 0), 0);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Tagihan Klien"
        summary="Khusus admin platform. Langganan, invoice, dan konfirmasi transfer semua klien. Data operasional klien tidak dibuka di sini."
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : (
        <>
          {data.schedulerEnabled === false ? (
            <Alert tone="info">Penagihan otomatis sedang nonaktif (BILLING_SCHEDULER_ENABLED). Invoice, tunggakan, dan penangguhan tidak berjalan sendiri.</Alert>
          ) : null}

          <StatGrid>
            <StatCard label="Menunggu konfirmasi" value={formatNumber(data.pending.length)} tone={data.pending.length ? "warning" : "neutral"} />
            <StatCard label="Invoice belum dibayar" value={formatNumber(data.openInvoices.length)} hint={rupiah(openTotal)} tone={data.openInvoices.length ? "warning" : "neutral"} />
            <StatCard label="Menunggak" value={formatNumber(counts.past_due ?? 0)} tone={counts.past_due ? "danger" : "neutral"} />
            <StatCard label="Ditangguhkan" value={formatNumber(counts.suspended ?? 0)} tone={counts.suspended ? "danger" : "neutral"} />
          </StatGrid>

          <Card className="overflow-hidden">
            <CardHeader title={`Konfirmasi transfer menunggu (${data.pending.length})`} />
            <DataTable
              rows={data.pending}
              columns={pendingColumns}
              rowKey={(p) => p.id}
              caption="Konfirmasi transfer menunggu"
              empty={<p className="px-5 py-4 text-sm text-stone-400">Tidak ada yang menunggu.</p>}
            />
          </Card>

          <Card className="overflow-hidden">
            <div className="border-b border-line p-3 sm:p-4">
              <FilterChips
                label="Status langganan"
                value={statusFilter}
                onChange={(status) => update({ status })}
                chips={[
                  { value: "", label: "Semua", count: tenants.length },
                  { value: "trialing", label: "Masa uji coba", count: counts.trialing ?? 0 },
                  { value: "active", label: "Aktif", count: counts.active ?? 0 },
                  { value: "past_due", label: "Menunggak", count: counts.past_due ?? 0 },
                  { value: "suspended", label: "Ditangguhkan", count: counts.suspended ?? 0 },
                  { value: "cancelled", label: "Berhenti", count: counts.cancelled ?? 0 },
                  { value: "none", label: "Tanpa paket", count: counts.none ?? 0 },
                ]}
              />
            </div>
            <DataTable
              rows={visible}
              columns={tenantColumns}
              rowKey={(t) => t.id}
              onRowClick={(t) => setOpen(t.id)}
              activeKey={open ? Number(open) : null}
              caption="Langganan klien"
              empty={<p className="py-6 text-center text-sm text-stone-400">Belum ada klien.</p>}
            />
          </Card>

          <Card className="overflow-hidden">
            <CardHeader title="Invoice belum dibayar" />
            <DataTable
              rows={data.openInvoices}
              columns={invoiceColumns}
              rowKey={(i) => i.id}
              caption="Invoice belum dibayar"
              empty={<p className="px-5 py-4 text-sm text-stone-400">Tidak ada.</p>}
            />
          </Card>
        </>
      )}

      <Sheet open={open !== null} onOpenChange={(value) => (!value ? setOpen(null) : undefined)} title={current?.name ?? "Klien"} breadcrumb={<>Tagihan Klien</>}>
        {current && data ? (
          <div className="space-y-5">
            {currentSub ? (
              <dl className="grid grid-cols-2 gap-3 text-sm">
                <div>
                  <dt className="text-xs text-stone-500">Paket</dt>
                  <dd className="font-medium text-ink">
                    {currentSub.plan?.name ?? "—"} · {currentSub.cycle_label}
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-stone-500">Status</dt>
                  <dd>
                    <Badge tone={SUBSCRIPTION_TONE[currentSub.status] ?? "neutral"}>{currentSub.status_label ?? currentSub.status}</Badge>
                  </dd>
                </div>
                <div>
                  <dt className="text-xs text-stone-500">Sampai</dt>
                  <dd className="font-medium text-ink">{currentSub.paid_through ? formatDate(currentSub.paid_through) : "—"}</dd>
                </div>
                {currentSub.cancel_at_period_end ? (
                  <div>
                    <dt className="text-xs text-stone-500">Catatan</dt>
                    <dd className="text-stone-600">berhenti di akhir periode</dd>
                  </div>
                ) : null}
              </dl>
            ) : (
              <p className="text-sm text-stone-500">Tanpa paket (tidak dibatasi).</p>
            )}
            <Card>
              <CardHeader title={currentSub ? "Ganti paket" : "Mulai uji coba"} />
              <CardBody>
                <PlanChangeForm key={`${current.id}:${currentSub?.plan_id ?? ""}:${currentSub?.billing_cycle ?? ""}`} tenant={current} subscription={currentSub ?? null} plans={data.plans} />
              </CardBody>
            </Card>
            {currentSub ? (
              <Card>
                <CardHeader title="Berhenti / aktifkan" />
                <CardBody>
                  <SubscriptionActions tenant={current} subscription={currentSub} />
                </CardBody>
              </Card>
            ) : null}
          </div>
        ) : !data ? (
          <div className="space-y-3" aria-busy="true">
            <Skeleton className="h-6 w-1/2" />
            <Skeleton className="h-24" />
          </div>
        ) : (
          <EmptyState title="Klien tidak ditemukan" />
        )}
      </Sheet>
    </div>
  );
}
