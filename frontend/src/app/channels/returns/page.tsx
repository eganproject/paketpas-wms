"use client";

import Link from "next/link";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { AccountSelect, type ChannelAccountRow } from "@/components/channels/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { Paginated } from "@/lib/types";

interface ChannelReturnRow {
  id: number;
  channel_account_id: number;
  external_return_id: string;
  external_order_id: string | null;
  status: string | null;
  reason: string | null;
  reason_label?: string | null;
  tracking_number: string | null;
  link_status: string | null;
  link_label?: string | null;
  link_note: string | null;
  item_quantity?: number;
  external_created_at: string | null;
  account?: { id: number; name: string; channel?: string } | null;
  return_receipt?: { id: number; code: string; status?: string } | null;
}

interface ReturnsIndex {
  returns: Paginated<ChannelReturnRow>;
  accounts: ChannelAccountRow[];
  counts: Record<string, number> | [];
  linkLabels: Record<string, string>;
}

const LINK_TONES: Record<string, "success" | "warning" | "danger" | "neutral"> = {
  linked: "success",
  needs_mapping: "warning",
  dismissed: "danger",
};

function LinkCell({ row, canViewReceipt }: { row: ChannelReturnRow; canViewReceipt: boolean }) {
  const receipt = row.return_receipt;
  return (
    <div className="min-w-0 space-y-1">
      <div className="flex flex-wrap items-center gap-1.5">
        <Badge tone={LINK_TONES[row.link_status ?? ""] ?? "neutral"}>{row.link_label ?? "—"}</Badge>
        {receipt ? (
          canViewReceipt ? (
            <Link href={linkHref(`/admin/returns/${receipt.id}`)} className="font-mono text-sm text-ink underline-offset-2 hover:underline" onClick={(e) => e.stopPropagation()}>
              {receipt.code}
            </Link>
          ) : (
            <span className="font-mono text-sm">{receipt.code}</span>
          )
        ) : null}
      </div>
      {row.link_note ? <p className="text-xs text-stone-500">{row.link_note}</p> : null}
      {row.link_status === "needs_mapping" ? (
        <Link href={`/channels/listings?account=${row.channel_account_id}&status=unmapped`} className="inline-block text-xs text-ink underline">
          Buka pemetaan SKU
        </Link>
      ) : null}
    </div>
  );
}

export default function ChannelReturnsPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const retry = useAdminAction({ followRedirect: false });
  const { data, isLoading, error, refetch } = useAdminPage<ReturnsIndex>("/admin/channels/returns", query);

  const header = (
    <PageHeader
      title="Retur dari Toko"
      summary="Retur yang diajukan pembeli di marketplace. Begitu barang dikirim balik, dokumen retur gudang disiapkan sebagai draf."
      actions={
        <Can ability="channels.map">
          <Can ability="returns.create">
            <Button variant="secondary" onClick={() => retry.mutate({ method: "POST", path: "/admin/channels/returns/retry" })} loading={retry.isPending}>
              <Icons.refresh /> Siapkan dokumen yang tertunda
            </Button>
          </Can>
        </Can>
      }
    />
  );

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-5">
        {header}
        <PageSkeleton />
      </div>
    );
  }

  const counts = Array.isArray(data.counts) ? {} : data.counts;
  const total = Object.values(counts).reduce((sum, n) => sum + Number(n), 0);
  const canViewReceipt = can("returns.view");
  const filtered = Boolean(get("search") || get("account") || get("link"));

  const columns: Column<ChannelReturnRow>[] = [
    {
      key: "return",
      header: "Retur",
      primary: true,
      cell: (r) => (
        <div className="min-w-0">
          <p className="font-mono text-sm text-ink">{r.external_return_id}</p>
          <p className="text-xs text-stone-500">
            Pesanan <span className="font-mono">{r.external_order_id ?? "—"}</span> · {r.account?.name}
          </p>
          <p className="text-xs text-stone-400">
            {r.status} · {r.external_created_at ? formatDateTime(r.external_created_at) : "-"}
          </p>
        </div>
      ),
    },
    { key: "reason", header: "Alasan", cell: (r) => r.reason_label ?? r.reason ?? "—" },
    { key: "qty", header: "Barang", align: "right", cell: (r) => formatNumber(r.item_quantity ?? 0) },
    { key: "tracking", header: "Resi retur", cell: (r) => (r.tracking_number ? <Sku value={r.tracking_number} /> : "—") },
    { key: "link", header: "Dokumen gudang", cell: (r) => <LinkCell row={r} canViewReceipt={canViewReceipt} /> },
  ];

  return (
    <div className="space-y-5">
      {header}

      <Card className="p-4 text-[13px] leading-relaxed text-stone-600">
        Dokumen yang disiapkan tetap mengikuti alur gudang: scan resi paket retur di Stasiun Retur, periksa kondisi barang, lalu ajukan dan setujui. Stok baru bertambah setelah disetujui.
      </Card>

      <Card className="space-y-3 p-3 sm:p-4">
        <Toolbar>
          <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="No. retur, no. pesanan, atau resi retur" className="min-w-0 flex-1" />
          <AccountSelect accounts={data.accounts} value={get("account")} onChange={(account) => update({ account })} className="sm:w-52" />
        </Toolbar>
        <FilterChips
          label="Status dokumen gudang"
          value={get("link")}
          onChange={(link) => update({ link })}
          chips={[{ value: "", label: "Semua status", count: total }, ...Object.entries(data.linkLabels).map(([value, label]) => ({ value, label, count: Number(counts[value] ?? 0) }))]}
        />
      </Card>

      <Card className="overflow-hidden">
        {data.returns.data.length === 0 ? (
          <EmptyState
            icon={Icons.returnArrow}
            title={filtered ? "Tidak ada retur yang cocok" : "Belum ada retur dari toko"}
            description={filtered ? "Ubah pencarian atau saringan." : "Retur muncul setelah sinkron retur berjalan untuk toko yang sinkron pesanannya aktif."}
            action={
              filtered ? (
                <Button variant="secondary" size="sm" onClick={() => update({ search: null, account: null, link: null })}>
                  Hapus saringan
                </Button>
              ) : undefined
            }
          />
        ) : (
          <>
            <DataTable rows={data.returns.data} columns={columns} rowKey={(r) => r.id} caption="Retur dari toko" />
            <Pagination meta={data.returns.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="retur" />
          </>
        )}
      </Card>
    </div>
  );
}
