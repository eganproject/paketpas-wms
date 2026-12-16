"use client";

import Link from "next/link";
import { SUBSCRIPTION_TONE, rupiah } from "@/components/billing/shared";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { Badge } from "@/components/ui/badge";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Bars } from "@/components/ui/charts";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDate, formatDateTime, formatNumber, formatRelative, formatRupiahShort } from "@/lib/format";

interface ClientRow {
  id: number;
  name: string;
  is_active: boolean;
  plan: string | null;
  status: string | null;
  status_label: string | null;
  paid_through: string | null;
  trial_ends_at: string | null;
  contract_ends_on: string | null;
  last_login_at: string | null;
  contact_name: string | null;
  contact_phone: string | null;
}

interface Overview {
  stats: {
    tenants: number;
    active_tenants: number;
    without_subscription: number;
    mrr: number;
    arr: number;
    open_invoices: number;
    open_total: number;
    overdue_total: number;
    pending_payments: number;
    revenue_this_month: number;
    new_this_month: number;
  };
  statusCounts: Record<string, number>;
  statusLabels: Record<string, string>;
  revenue: { month: string; label: string; amount: number }[];
  contractsEnding: ClientRow[];
  trialsEnding: ClientRow[];
  overdue: ClientRow[];
  quiet: ClientRow[];
  moduleUsage: { code: string; label: string; tenants: number }[];
  recent: { id: number; description: string; user_name: string | null; created_at: string | null; tenant?: { id: number; name: string } | null }[];
  contractWarnDays: number;
}

export default function PlatformOverviewPage() {
  const { session } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<Overview>(session?.user.is_platform_admin === false ? null : "/admin/platform/overview");

  if (session && !session.user.is_platform_admin) {
    return <EmptyState icon={Icons.lock} title="Khusus admin platform" description="Halaman ini hanya untuk admin platform Paketpas." />;
  }

  return (
    <div className="space-y-5">
      <PageHeader
        title="Ringkasan Pemilik"
        summary="Pendapatan, status klien, dan siapa yang perlu dihubungi. Data operasional klien tidak tampil di sini."
        actions={
          <Link href="/platform/tenants" className="text-sm font-medium text-brand-700 hover:underline">
            Semua klien
          </Link>
        }
      />

      {error ? (
        <ErrorState error={error} onRetry={() => refetch()} />
      ) : isLoading || !data ? (
        <div className="space-y-3" aria-busy="true">
          <Skeleton className="h-24" />
          <Skeleton className="h-64" />
        </div>
      ) : (
        <>
          <StatGrid>
            <StatCard label="Pendapatan bulanan (MRR)" value={formatRupiahShort(data.stats.mrr)} hint={`Setahun ± ${formatRupiahShort(data.stats.arr)} · langganan aktif & menunggak`} tone="brand" />
            <StatCard label="Diterima bulan ini" value={formatRupiahShort(data.stats.revenue_this_month)} hint="Transfer yang sudah dikonfirmasi" tone="success" />
            <StatCard
              label="Belum dibayar"
              value={formatRupiahShort(data.stats.open_total)}
              hint={`${formatNumber(data.stats.open_invoices)} invoice · lewat jatuh tempo ${formatRupiahShort(data.stats.overdue_total)}`}
              tone={data.stats.overdue_total ? "danger" : data.stats.open_total ? "warning" : "neutral"}
              href="/platform/billing"
            />
            <StatCard
              label="Menunggu konfirmasi"
              value={formatNumber(data.stats.pending_payments)}
              hint="Transfer yang dikirim klien"
              tone={data.stats.pending_payments ? "warning" : "neutral"}
              href="/platform/billing"
            />
          </StatGrid>

          <div className="grid gap-4 lg:grid-cols-3">
            <Card className="lg:col-span-2">
              <CardHeader title="Pembayaran diterima, 6 bulan" />
              <CardBody>
                <Bars data={data.revenue.map((r) => ({ label: r.label, value: r.amount }))} height={200} valueLabel="Diterima" formatter={(v) => rupiah(Number(v))} />
              </CardBody>
            </Card>
            <Card>
              <CardHeader title={`Klien (${formatNumber(data.stats.tenants)})`} description={`${formatNumber(data.stats.new_this_month)} baru bulan ini`} />
              <CardBody>
                <ul className="space-y-2 text-sm" aria-label="Klien per status">
                  {Object.entries(data.statusLabels).map(([status, label]) => (
                    <li key={status} className="flex items-center justify-between">
                      <Badge tone={SUBSCRIPTION_TONE[status] ?? "neutral"}>{label}</Badge>
                      <span className="tabular-nums text-ink">{formatNumber(data.statusCounts[status] ?? 0)}</span>
                    </li>
                  ))}
                  <li className="flex items-center justify-between">
                    <Badge tone="neutral">Tanpa paket</Badge>
                    <span className="tabular-nums text-ink">{formatNumber(data.stats.without_subscription)}</span>
                  </li>
                  <li className="flex items-center justify-between border-t border-line pt-2 text-stone-500">
                    <span>Akun nonaktif</span>
                    <span className="tabular-nums">{formatNumber(data.stats.tenants - data.stats.active_tenants)}</span>
                  </li>
                </ul>
              </CardBody>
            </Card>
          </div>

          <div className="grid gap-4 lg:grid-cols-2">
            <ClientList
              title="Kontrak hampir selesai"
              description={`Kontrak minimal berakhir dalam ${data.contractWarnDays} hari. Saatnya tawarkan perpanjangan.`}
              rows={data.contractsEnding}
              detail={(r) => `Selesai ${formatDate(r.contract_ends_on)}`}
              empty="Tidak ada kontrak yang segera berakhir."
            />
            <ClientList
              title="Menunggak / ditangguhkan"
              description="Invoice lewat jatuh tempo. Klien ditangguhkan hanya bisa melihat data."
              rows={data.overdue}
              detail={(r) => (r.paid_through ? `Dibayar sampai ${formatDate(r.paid_through)}` : "")}
              empty="Semua klien membayar tepat waktu."
              tone="danger"
            />
            <ClientList
              title="Uji coba segera habis"
              description="Uji coba berakhir dalam 7 hari."
              rows={data.trialsEnding}
              detail={(r) => `Uji coba sampai ${formatDate(r.trial_ends_at)}`}
              empty="Tidak ada uji coba yang segera habis."
            />
            <ClientList
              title="Jarang dipakai"
              description="Berlangganan tetapi tidak ada yang login 14 hari terakhir. Risiko berhenti."
              rows={data.quiet}
              detail={(r) => (r.last_login_at ? `Login terakhir ${formatRelative(r.last_login_at)}` : "Belum pernah login")}
              empty="Semua klien aktif memakai Paketpas."
            />
          </div>

          <div className="grid gap-4 lg:grid-cols-3">
            <Card>
              <CardHeader title="Modul terbuka" description="Jumlah klien aktif yang bisa memakai tiap modul." />
              <CardBody>
                {data.moduleUsage.length ? (
                  <ul className="space-y-2 text-sm">
                    {data.moduleUsage.map((m) => (
                      <li key={m.code} className="flex items-center justify-between gap-3">
                        <span className="text-ink">{m.label}</span>
                        <span className="tabular-nums text-stone-600">{formatNumber(m.tenants)} klien</span>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="text-sm text-stone-400">Belum ada modul berbayar.</p>
                )}
              </CardBody>
            </Card>
            <Card className="lg:col-span-2">
              <CardHeader title="Perubahan terbaru" description="Tindakan admin platform: klien, modul, paket, pembayaran." />
              <CardBody>
                {data.recent.length ? (
                  <ol className="space-y-2.5">
                    {data.recent.map((r) => (
                      <li key={r.id} className="flex gap-3 text-sm">
                        <span className="w-32 shrink-0 text-stone-400 tabular-nums">{r.created_at ? formatDateTime(r.created_at) : "-"}</span>
                        <div className="min-w-0">
                          <p className="text-ink">
                            {r.tenant ? (
                              <Link className="font-medium hover:underline" href={`/platform/tenants/detail?id=${r.tenant.id}`}>
                                {r.tenant.name}
                              </Link>
                            ) : (
                              <span className="font-medium">Platform</span>
                            )}
                            : {r.description}
                          </p>
                          {r.user_name ? <p className="text-xs text-stone-500">{r.user_name}</p> : null}
                        </div>
                      </li>
                    ))}
                  </ol>
                ) : (
                  <p className="text-sm text-stone-400">Belum ada perubahan.</p>
                )}
              </CardBody>
            </Card>
          </div>
        </>
      )}
    </div>
  );
}

function ClientList({
  title,
  description,
  rows,
  detail,
  empty,
  tone,
}: {
  title: string;
  description: string;
  rows: ClientRow[];
  detail: (row: ClientRow) => string;
  empty: string;
  tone?: "danger";
}) {
  return (
    <Card className="overflow-hidden">
      <CardHeader
        title={
          <span className="flex items-center gap-2">
            {title}
            {rows.length ? <Badge tone={tone === "danger" ? "danger" : "warning"}>{rows.length}</Badge> : null}
          </span>
        }
        description={description}
      />
      {rows.length ? (
        <ul className="divide-y divide-line" aria-label={title}>
          {rows.map((r) => (
            <li key={r.id}>
              <Link href={`/platform/tenants/detail?id=${r.id}`} className="flex items-center justify-between gap-3 px-4 py-2.5 hover:bg-stone-50 sm:px-5">
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium text-ink">{r.name}</p>
                  <p className="truncate text-xs text-stone-500">
                    {[r.plan, detail(r), r.contact_name ? `PIC ${r.contact_name}` : null, r.contact_phone].filter(Boolean).join(" · ")}
                  </p>
                </div>
                {r.status ? <Badge tone={SUBSCRIPTION_TONE[r.status] ?? "neutral"}>{r.status_label ?? r.status}</Badge> : null}
              </Link>
            </li>
          ))}
        </ul>
      ) : (
        <p className="px-5 py-5 text-sm text-stone-400">{empty}</p>
      )}
    </Card>
  );
}
