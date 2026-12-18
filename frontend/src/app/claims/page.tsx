"use client";

import Link from "next/link";
import { useState, type ReactNode } from "react";
import { MarketplaceMark, rupiah } from "@/components/channels/shared";
import { NewClaimModal } from "@/components/claims/claim-form";
import { KIND_TONES, STATUS_TONES, type Claim, type ClaimAccount, type ClaimCandidate } from "@/components/claims/types";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { FilterBar, toOptions } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface ClaimsIndex {
  tab: "claims" | "candidates";
  claims?: Paginated<Claim>;
  candidates?: ClaimCandidate[];
  statusLabels: Record<string, string>;
  typeLabels: Record<string, string>;
  partyLabels: Record<string, string>;
  kindLabels: Record<string, string>;
  accounts: ClaimAccount[];
  candidateCounts: Record<string, number>;
  summary: {
    open: number;
    open_value?: number;
    overdue: number;
    due_soon: number;
    received_value?: number;
    rejected: number;
    counts: Record<string, number>;
  };
  settings: { return_overdue_days: number; transit_overdue_days: number };
  canCreate: boolean;
  canResolve: boolean;
}

type Source = { kind: string; id: number } | { order?: string };

export default function ClaimsPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const canValue = can("fields.selling_price");
  const tab = get("tab") === "candidates" ? "candidates" : "claims";
  const { data, isLoading, error, refetch } = useAdminPage<ClaimsIndex>("/admin/claims", query);
  const [source, setSource] = useState<Source | null>(null);
  const [askOrder, setAskOrder] = useState(false);
  const [orderNo, setOrderNo] = useState("");

  const header = (actions?: ReactNode) => (
    <PageHeader
      title="Klaim Retur & Barang Hilang"
      summary="Lacak retur yang tidak kembali dan paket hilang/rusak di kurir, simpan buktinya, dan catat dana klaim yang diterima."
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

  const candidateTotal = Object.values(data.candidateCounts).reduce((a, b) => a + b, 0);
  const s = data.summary;

  const claimColumns: Column<Claim>[] = [
    {
      key: "code",
      header: "Klaim",
      primary: true,
      cell: (c) => (
        <div className="min-w-0">
          <Link href={`/claims/detail?id=${c.id}`} className="font-mono text-sm font-medium text-ink hover:underline">
            {c.code}
          </Link>
          <p className="text-xs text-stone-500">{c.type_label}</p>
        </div>
      ),
    },
    {
      key: "order",
      header: "Pesanan / resi",
      cell: (c) => (
        <div className="min-w-0 text-sm">
          <p className="font-mono">{c.external_order_id ?? "-"}</p>
          <p className="inline-flex items-center gap-1 text-xs text-stone-500">
            {c.account ? (
              <>
                <MarketplaceMark channel={c.account.channel} /> {c.account.name} ·{" "}
              </>
            ) : null}
            {c.tracking_number ?? "tanpa resi"}
            {c.courier ? ` · ${c.courier}` : ""}
          </p>
        </div>
      ),
    },
    { key: "party", header: "Ke", hideOnMobile: true, cell: (c) => <span className="text-sm text-stone-600">{c.party_label}</span> },
    {
      key: "deadline",
      header: "Batas klaim",
      hideOnMobile: true,
      cell: (c) =>
        c.deadline_date ? (
          <span className={cn("text-sm", c.is_overdue ? "font-medium text-red-600" : "text-stone-600")}>
            {formatDate(c.deadline_date)}
            {c.is_overdue ? " (lewat)" : ""}
          </span>
        ) : (
          <span className="text-stone-400">—</span>
        ),
    },
    ...(canValue
      ? [
          {
            key: "value",
            header: "Nilai",
            align: "right" as const,
            cell: (c: Claim) => (
              <div>
                <p>{rupiah(c.claimed_amount)}</p>
                {c.status === "paid" ? <p className="text-xs text-emerald-700">diterima {rupiah(c.received_amount)}</p> : null}
              </div>
            ),
          },
        ]
      : []),
    {
      key: "status",
      header: "Status",
      cell: (c) => (
        <div className="space-y-1">
          <Badge tone={STATUS_TONES[c.status] ?? "neutral"}>{c.status_label}</Badge>
          <p className="flex items-center gap-1 text-xs text-stone-500">
            <Icons.camera className="size-3" /> {formatNumber(c.attachments_count ?? 0)} bukti
          </p>
        </div>
      ),
    },
  ];

  const candidateColumns: Column<ClaimCandidate>[] = [
    {
      key: "kind",
      header: "Kejadian",
      primary: true,
      cell: (c) => (
        <div className="min-w-0 space-y-1">
          <Badge tone={KIND_TONES[c.kind]}>{c.kind_label}</Badge>
          <p className="text-xs text-stone-500">{c.detail}</p>
        </div>
      ),
    },
    {
      key: "order",
      header: "Pesanan / resi",
      cell: (c) => (
        <div className="min-w-0 text-sm">
          <p className="font-mono">{c.external_order_id ?? "-"}</p>
          <p className="inline-flex items-center gap-1 text-xs text-stone-500">
            {c.account ? (
              <>
                <MarketplaceMark channel={c.account.channel} /> {c.account.name} ·{" "}
              </>
            ) : c.marketplace ? (
              `${c.marketplace} · `
            ) : null}
            {c.tracking_number ?? "tanpa resi"}
            {c.courier ? ` · ${c.courier}` : ""}
          </p>
          {c.document ? <p className="text-xs text-stone-400">Dokumen retur {c.document.code}</p> : null}
        </div>
      ),
    },
    {
      key: "days",
      header: "Lama",
      align: "right",
      cell: (c) => (
        <div>
          <p className={cn("font-medium tabular", (c.days ?? 0) >= 21 ? "text-red-600" : "text-ink")}>{c.days ?? "-"} hari</p>
          <p className="text-xs text-stone-500">{formatDate(c.since)}</p>
        </div>
      ),
    },
    ...(canValue ? [{ key: "value", header: "Perkiraan nilai", align: "right" as const, hideOnMobile: true, cell: (c: ClaimCandidate) => rupiah(c.estimated_value) }] : []),
    ...(data.canCreate
      ? [
          {
            key: "action",
            header: "",
            align: "right" as const,
            cell: (c: ClaimCandidate) => (
              <Button size="sm" variant="secondary" onClick={() => setSource({ kind: c.kind, id: c.id })}>
                Buat klaim
              </Button>
            ),
          },
        ]
      : []),
  ];

  const statusChips = [
    { value: "", label: "Semua" },
    { value: "open", label: "Masih berjalan", count: s.open },
    { value: "overdue", label: "Lewat batas", count: s.overdue },
    ...(["draft", "submitted", "paid", "rejected"] as const).map((value) => ({ value, label: data.statusLabels[value], count: s.counts[value] ?? 0 })),
  ];
  const kindChips = [
    { value: "", label: "Semua", count: candidateTotal },
    ...Object.entries(data.kindLabels).map(([value, label]) => ({ value, label, count: data.candidateCounts[value] ?? 0 })),
  ];

  const claimsTab = (
    <div className="space-y-4">
      <Card className="p-3 sm:p-4">
        <FilterBar
          search="Cari no. klaim, pesanan, resi, atau tiket"
          chips={{ key: "status", label: "Status", all: false, chips: statusChips }}
          filters={[
            { kind: "date", label: "Tanggal kejadian", primary: true },
            { kind: "select", key: "type", label: "Jenis", options: Object.entries(data.typeLabels).map(([value, label]) => ({ value, label })) },
            { kind: "select", key: "account", label: "Toko", options: toOptions(data.accounts) },
          ]}
        />
      </Card>
      <Card className="overflow-hidden">
        {!data.claims || data.claims.data.length === 0 ? (
          <EmptyState
            icon={Icons.shield}
            title="Belum ada klaim"
            description={candidateTotal ? `Ada ${formatNumber(candidateTotal)} kejadian yang perlu dicek di tab Perlu Diklaim.` : "Klaim yang dibuat dari retur atau paket bermasalah muncul di sini."}
          />
        ) : (
          <>
            <DataTable rows={data.claims.data} columns={claimColumns} rowKey={(c) => c.id} caption="Daftar klaim" />
            <Pagination meta={data.claims.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="klaim" />
          </>
        )}
      </Card>
    </div>
  );

  const candidatesTab = (
    <div className="space-y-4">
      <Card className="space-y-2 p-3 sm:p-4">
        <FilterBar chips={{ key: "kind", label: "Kejadian", all: false, chips: kindChips }} filters={[{ kind: "select", key: "account", label: "Toko", options: toOptions(data.accounts), primary: true }]} />
        <p className="text-xs text-stone-500">
          Retur dianggap tidak kembali setelah {data.settings.return_overdue_days} hari, paket dianggap tertahan setelah {data.settings.transit_overdue_days} hari dikirim
          (ubah di Pengaturan Modul). Kejadian yang sudah dibuatkan klaim tidak muncul lagi.
        </p>
      </Card>
      <Card className="overflow-hidden">
        {!data.candidates || data.candidates.length === 0 ? (
          <EmptyState icon={Icons.circleCheck} title="Tidak ada yang perlu diklaim" description="Semua retur sudah kembali dan tidak ada paket yang tertahan di kurir." />
        ) : (
          <DataTable rows={data.candidates} columns={candidateColumns} rowKey={(c) => c.key} caption="Kejadian yang perlu diklaim" />
        )}
      </Card>
    </div>
  );

  return (
    <div className="space-y-5">
      {header(
        <>
          <Button asChild variant="secondary">
            <a href={buildUrl("/admin/claims/export", query)} download>
              <Icons.download /> Unduh Excel
            </a>
          </Button>
          {data.canCreate ? (
            <Button variant="primary" onClick={() => setAskOrder(true)}>
              <Icons.plus /> Klaim baru
            </Button>
          ) : null}
        </>,
      )}

      <StatGrid>
        <StatCard
          label="Perlu diklaim"
          value={formatNumber(candidateTotal)}
          hint="retur belum kembali & paket tertahan"
          tone={candidateTotal ? "warning" : "neutral"}
          icon={<Icons.alert />}
          href="/claims?tab=candidates"
        />
        <StatCard label="Klaim berjalan" value={formatNumber(s.open)} hint={canValue && s.open_value !== undefined ? rupiah(s.open_value) : undefined} icon={<Icons.clock />} />
        <StatCard
          label="Lewat batas / ≤ 2 hari"
          value={`${formatNumber(s.overdue)} / ${formatNumber(s.due_soon)}`}
          hint="belum diajukan"
          tone={s.overdue ? "danger" : s.due_soon ? "warning" : "neutral"}
          icon={<Icons.calendar />}
        />
        {canValue && s.received_value !== undefined ? (
          <StatCard label="Dana klaim diterima (30 hari)" value={rupiah(s.received_value)} hint={`${formatNumber(s.rejected)} klaim ditolak`} tone="success" icon={<Icons.wallet />} />
        ) : (
          <StatCard label="Ditolak (30 hari)" value={formatNumber(s.rejected)} icon={<Icons.circleX />} />
        )}
      </StatGrid>

      <Tabs
        value={tab}
        onValueChange={(value) => update({ tab: value === "claims" ? null : value, status: null, kind: null })}
        tabs={[
          { value: "claims", label: "Klaim", content: tab === "claims" ? claimsTab : null },
          {
            value: "candidates",
            label: (
              <span className="inline-flex items-center gap-1.5">
                Perlu Diklaim {candidateTotal ? <Badge tone="warning">{formatNumber(candidateTotal)}</Badge> : null}
              </span>
            ),
            content: tab === "candidates" ? candidatesTab : null,
          },
        ]}
      />

      <Modal
        open={askOrder}
        onOpenChange={setAskOrder}
        size="sm"
        title="Klaim baru"
        description="Isi nomor pesanan atau resi supaya toko, kurir, dan barang terisi otomatis. Boleh dikosongkan."
        footer={
          <>
            <Button variant="ghost" onClick={() => setAskOrder(false)}>
              Batal
            </Button>
            <Button
              variant="primary"
              onClick={() => {
                setAskOrder(false);
                setSource({ order: orderNo.trim() });
              }}
            >
              Lanjut
            </Button>
          </>
        }
      >
        <Field label="No. pesanan / resi">
          <Input value={orderNo} onChange={(e) => setOrderNo(e.target.value)} autoFocus className="font-mono" />
        </Field>
      </Modal>

      {source ? <NewClaimModal source={source} onClose={() => setSource(null)} /> : null}
    </div>
  );
}
