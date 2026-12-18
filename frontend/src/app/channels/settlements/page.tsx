"use client";

import Link from "next/link";
import { useState, type ReactNode } from "react";
import { MarketplaceMark, rupiah } from "@/components/channels/shared";
import { Icons } from "@/components/icons";
import { Badge, type BadgeTone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { Alert, EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { FilterBar, toOptions } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatDateTime, formatNumber, formatRelative } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface SettlementOrder {
  id: number;
  channel_account_id: number;
  external_order_id: string;
  status: string | null;
  ordered_at: string | null;
  total_amount: string | number | null;
  settlement_amount: string | number | null;
  payout_amount: string | number | null;
  payout_released_at: string | null;
  recon_state: string;
  recon_note: string | null;
  recon_resolved_at: string | null;
  account?: { id: number; name: string; channel: string } | null;
}

interface AccountSummary {
  account_id: number;
  name: string;
  orders: number;
  sales: number;
  expected: number;
  paid: number;
  unpaid: number;
  problems: number;
}

interface SettlementsIndex {
  orders: Paginated<SettlementOrder>;
  summary: {
    states: Record<string, { count: number; expected: number; paid: number }>;
    totals: { orders: number; paid: number; unpaid: number; late: number; difference: number; problems: number };
    by_account: AccountSummary[];
  };
  stateLabels: Record<string, string>;
  accounts: Array<{ id: number; name: string; channel: string; payouts_synced_until: string | null }>;
  orphans: number;
  from: string;
  to: string;
  lateDays: number;
  canUpdate: boolean;
  /** Klaim retur & barang hilang per pesanan (bila modulnya terbuka). */
  claims?: Record<string, Array<{ id: number; code: string; status: string; status_label: string }>>;
}

const STATE_TONES: Record<string, BadgeTone> = {
  late: "danger",
  difference: "warning",
  unexpected: "purple",
  waiting: "info",
  matched: "success",
  resolved: "neutral",
};

function difference(o: SettlementOrder): number | null {
  if (o.payout_amount === null || o.settlement_amount === null) return null;
  return Number(o.payout_amount) - Number(o.settlement_amount);
}

export default function SettlementsPage() {
  const { query, get } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<SettlementsIndex>("/admin/channels/settlements", query);
  const pull = useAdminAction({ followRedirect: false });
  const resolve = useAdminAction({ followRedirect: false, onSuccess: () => setOpen(null) });
  const [open, setOpen] = useState<SettlementOrder | null>(null);
  const [note, setNote] = useState("");

  const header = (actions?: ReactNode) => (
    <PageHeader
      title="Rekonsiliasi Dana Marketplace"
      summary="Cocokkan dana yang seharusnya diterima per pesanan dengan dana yang benar-benar cair dari Shopee dan TikTok Shop."
      actions={actions}
    />
  );

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-5">
        {header()}
        <PageSkeleton />
      </div>
    );
  }

  const { totals, states } = data.summary;
  const stateChips = [
    { value: "", label: "Semua", count: totals.orders },
    { value: "problems", label: "Perlu dicek", count: totals.problems },
    ...Object.entries(data.stateLabels).map(([value, label]) => ({ value, label, count: states[value]?.count ?? 0 })),
  ];
  const lastSync = data.accounts
    .map((a) => a.payouts_synced_until)
    .filter(Boolean)
    .sort()
    .at(0);

  function openResolve(order: SettlementOrder) {
    setNote(order.recon_note ?? "");
    setOpen(order);
  }

  const columns: Column<SettlementOrder>[] = [
    {
      key: "order",
      header: "Pesanan",
      primary: true,
      cell: (o) => (
        <div className="min-w-0">
          <p className="font-mono text-sm text-ink">{o.external_order_id}</p>
          <p className="inline-flex items-center gap-1 text-xs text-stone-500">
            <MarketplaceMark channel={o.account?.channel} /> {o.account?.name} · {formatDateTime(o.ordered_at)}
          </p>
          {o.status ? <p className="text-xs text-stone-400">{o.status}</p> : null}
        </div>
      ),
    },
    { key: "sales", header: "Penjualan", align: "right", hideOnMobile: true, cell: (o) => rupiah(o.total_amount) },
    { key: "expected", header: "Seharusnya cair", align: "right", cell: (o) => (o.settlement_amount === null ? <span className="text-stone-400">Belum ada</span> : rupiah(o.settlement_amount)) },
    {
      key: "paid",
      header: "Sudah cair",
      align: "right",
      cell: (o) => (
        <div>
          <p>{o.payout_amount === null ? <span className="text-stone-400">—</span> : rupiah(o.payout_amount)}</p>
          {o.payout_released_at ? <p className="text-xs text-stone-500">{formatDate(o.payout_released_at)}</p> : null}
        </div>
      ),
    },
    {
      key: "diff",
      header: "Selisih",
      align: "right",
      cell: (o) => {
        const d = difference(o);
        if (d === null) return <span className="text-stone-400">—</span>;
        return <span className={cn("tabular", Math.abs(d) >= 1 ? (d < 0 ? "text-red-600" : "text-emerald-700") : "text-stone-500")}>{rupiah(d)}</span>;
      },
    },
    {
      key: "state",
      header: "Keadaan",
      cell: (o) => (
        <div className="space-y-1">
          <Badge tone={STATE_TONES[o.recon_state] ?? "neutral"}>{data.stateLabels[o.recon_state] ?? o.recon_state}</Badge>
          {o.recon_note ? <p className="max-w-56 text-xs text-stone-500">{o.recon_note}</p> : null}
          {(data.claims?.[String(o.id)] ?? []).map((c) => (
            <Link key={c.id} href={`/claims/detail?id=${c.id}`} className="block text-xs text-brand-700 hover:underline">
              Klaim {c.code} · {c.status_label}
            </Link>
          ))}
        </div>
      ),
    },
    ...(data.canUpdate
      ? [
          {
            key: "action",
            header: "",
            align: "right" as const,
            cell: (o: SettlementOrder) =>
              o.recon_state === "matched" ? null : (
                <Button variant="ghost" size="sm" onClick={() => openResolve(o)}>
                  {o.recon_resolved_at ? "Buka lagi" : "Tandai diperiksa"}
                </Button>
              ),
          },
        ]
      : []),
  ];

  const accountColumns: Column<AccountSummary>[] = [
    { key: "name", header: "Toko", primary: true, cell: (a) => <span className="font-medium text-ink">{a.name}</span> },
    { key: "orders", header: "Pesanan", align: "right", cell: (a) => formatNumber(a.orders) },
    { key: "sales", header: "Penjualan", align: "right", hideOnMobile: true, cell: (a) => rupiah(a.sales) },
    { key: "paid", header: "Sudah cair", align: "right", cell: (a) => rupiah(a.paid) },
    { key: "unpaid", header: "Belum cair", align: "right", cell: (a) => rupiah(a.unpaid) },
    { key: "problems", header: "Perlu dicek", align: "right", cell: (a) => (a.problems ? <span className="font-medium text-red-600">{formatNumber(a.problems)}</span> : "0") },
  ];

  return (
    <div className="space-y-5">
      {header(
        <>
          <Button asChild variant="secondary">
            <a href={buildUrl("/admin/channels/settlements/export", query)} download>
              <Icons.download /> Unduh Excel
            </a>
          </Button>
          {data.canUpdate ? (
            <Button variant="primary" loading={pull.isPending} onClick={() => pull.mutate({ method: "POST", path: "/admin/channels/settlements/pull" })}>
              <Icons.refresh /> Tarik dana sekarang
            </Button>
          ) : null}
        </>,
      )}

      <StatGrid>
        <StatCard label="Sudah cair" value={rupiah(totals.paid)} tone="success" icon={<Icons.wallet />} />
        <StatCard label="Belum cair" value={rupiah(totals.unpaid)} hint={`${formatNumber((states.waiting?.count ?? 0) + (states.late?.count ?? 0))} pesanan`} icon={<Icons.clock />} />
        <StatCard
          label={`Terlambat (> ${data.lateDays} hari)`}
          value={rupiah(totals.late)}
          hint={`${formatNumber(states.late?.count ?? 0)} pesanan`}
          tone={states.late?.count ? "danger" : "neutral"}
          icon={<Icons.alert />}
        />
        <StatCard label="Total selisih" value={rupiah(totals.difference)} hint={`${formatNumber(states.difference?.count ?? 0)} pesanan`} tone={states.difference?.count ? "warning" : "neutral"} icon={<Icons.calculator />} />
      </StatGrid>

      {data.orphans > 0 ? <Alert tone="info">{formatNumber(data.orphans)} pencairan belum cocok dengan pesanan di Paketpas (pesanan belum tertarik). Akan dicocokkan otomatis saat pesanannya masuk.</Alert> : null}

      <Card className="space-y-3 p-3 sm:p-4">
        <FilterBar
          search="Cari no. pesanan atau resi"
          chips={{ key: "state", label: "Keadaan", all: false, chips: stateChips }}
          filters={[
            { kind: "date", label: "Tanggal pesanan", primary: true },
            { kind: "select", key: "account", label: "Toko", options: toOptions(data.accounts), primary: true },
          ]}
        />
        <p className="text-xs text-stone-500">
          Periode pesanan {formatDate(data.from)} – {formatDate(data.to)}
          {get("from") ? "" : " (bawaan 60 hari terakhir)"}. Dana ditarik otomatis tiap beberapa jam
          {lastSync ? `; data cair terbaru sampai ${formatRelative(lastSync)}` : "; belum pernah ditarik"}.
        </p>
      </Card>

      {data.summary.by_account.length > 1 ? (
        <Card className="overflow-hidden">
          <DataTable rows={data.summary.by_account} columns={accountColumns} rowKey={(a) => a.account_id} caption="Ringkasan per toko" />
        </Card>
      ) : null}

      <Card className="overflow-hidden">
        {data.orders.data.length === 0 ? (
          <EmptyState icon={Icons.wallet} title="Tidak ada pesanan pada saringan ini" description="Pesanan selesai dan dana cairnya muncul setelah sinkron pesanan dan tarik dana berjalan." />
        ) : (
          <>
            <DataTable rows={data.orders.data} columns={columns} rowKey={(o) => o.id} caption="Rekonsiliasi per pesanan" />
            <PaginationRow meta={data.orders.meta} />
          </>
        )}
      </Card>

      <Modal
        open={open !== null}
        onOpenChange={(v) => !v && setOpen(null)}
        size="sm"
        title={open?.recon_resolved_at ? "Buka lagi pesanan ini?" : "Tandai sudah diperiksa"}
        description={open ? `Pesanan ${open.external_order_id}` : undefined}
        footer={
          <>
            <Button variant="ghost" onClick={() => setOpen(null)}>
              Batal
            </Button>
            <Button
              variant="primary"
              loading={resolve.isPending}
              onClick={() => open && resolve.mutate({ method: "PUT", path: `/admin/channels/settlements/${open.id}`, body: { resolved: !open.recon_resolved_at, note: note || null } })}
            >
              {open?.recon_resolved_at ? "Buka lagi" : "Simpan"}
            </Button>
          </>
        }
      >
        <label className="block">
          <span className="mb-1 block text-[13px] font-medium text-ink">Catatan</span>
          <Input value={note} onChange={(e) => setNote(e.target.value)} maxLength={255} placeholder="Mis. potongan ongkir sudah dikonfirmasi CS" />
        </label>
      </Modal>
    </div>
  );
}

function PaginationRow({ meta }: { meta: SettlementsIndex["orders"]["meta"] }) {
  const { update } = useQueryState();
  return <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pesanan" />;
}
