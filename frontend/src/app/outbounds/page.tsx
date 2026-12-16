"use client";

import { hasManyWarehouses, WarehouseFilter } from "@/components/domain/warehouse";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { DateRangeFilter } from "@/components/inbounds/date-range-filter";
import { asRecord } from "@/components/inbounds/types";
import { OutboundDetail, StageBadge } from "@/components/outbounds/outbound-detail";
import type { OutboundRow, OutboundsIndex } from "@/components/outbounds/types";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DropdownMenu } from "@/components/ui/dropdown";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";

const FILTER_KEYS = ["search", "status", "from", "to", "range", "warehouse"] as const;

/** Tahap penjualan manual (Outbound::manualStages) bila server tidak mengirimnya. */
const DEFAULT_STAGES = {
  draft: { label: "Draft", variant: "neutral", icon: "document" },
  pending: { label: "Menunggu persetujuan", variant: "warning", icon: "clock" },
  rejected: { label: "Ditolak", variant: "danger", icon: "x-circle" },
  posted: { label: "Terkirim", variant: "success", icon: "check-circle" },
};

export default function OutboundsPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<OutboundsIndex>("/admin/outbounds", query);
  const action = useAdminAction({ followRedirect: false });

  const rows = data?.outbounds.data ?? [];
  const meta = data?.outbounds.meta;
  const stages = data?.stages ?? DEFAULT_STAGES;
  const counts = asRecord(data?.stage_counts);
  const filtered = FILTER_KEYS.some((key) => get(key));
  const openOutbound = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  const remove = async (outbound: OutboundRow) => {
    const ok = await confirm({ title: "Hapus dokumen ini?", description: `Draft ${outbound.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (!ok) return;
    action.mutate({ method: "DELETE", path: `/admin/outbounds/${outbound.id}` });
  };

  const columns: Column<OutboundRow>[] = [
    {
      key: "code",
      header: "Dokumen",
      sortKey: "date",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <p className="font-mono text-sm font-semibold text-ink">{row.code}</p>
          {hasManyWarehouses(data?.warehouses) && row.warehouse ? <p className="truncate text-xs text-stone-500">{row.warehouse.name}</p> : null}
          <p className="mt-0.5 text-xs text-stone-500">{formatDate(row.date)}</p>
        </div>
      ),
    },
    {
      key: "recipient",
      header: "Penerima",
      sortKey: "recipient",
      mobileLabel: "Penerima",
      cell: (row) => (
        <div className="min-w-0">
          <p className="truncate text-sm text-stone-800">{row.recipient}</p>
          {row.tracking_number ? <p className="font-mono text-[11px] text-stone-400">{row.tracking_number}</p> : null}
        </div>
      ),
    },
    {
      key: "quantity",
      header: <span title="Jumlah seluruh unit barang di dokumen ini.">Total Unit</span>,
      sortKey: "quantity",
      align: "right",
      mobileLabel: "Total unit",
      cell: (row) => <span className="tabular font-semibold text-ink">{formatNumber(row.total_quantity ?? row.items_sum_quantity)}</span>,
    },
    {
      key: "status",
      header: <span title="Draft masih bisa diubah. Menunggu = perlu persetujuan. Disetujui = stok sudah berkurang.">Status</span>,
      sortKey: "status",
      cell: (row) => <StageBadge outbound={row} />,
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (row) => (
        <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <DropdownMenu
            trigger={
              <Button variant="ghost" size="icon-sm" aria-label={`Aksi untuk ${row.code}`}>
                <Icons.more />
              </Button>
            }
            items={[
              { label: "Lihat detail", icon: <Icons.eye />, onSelect: () => router.push(linkHref(`/admin/outbounds/${row.id}`)) },
              { label: "Ubah", icon: <Icons.pencil />, onSelect: () => router.push(linkHref(`/admin/outbounds/${row.id}/edit`)), hidden: !(can("outbounds.update") && row.is_editable) },
              { label: "Hapus", icon: <Icons.trash />, danger: true, separatorBefore: true, onSelect: () => remove(row), hidden: !(can("outbounds.delete") && row.is_editable) },
            ]}
          />
        </div>
      ),
    },
  ];

  const openRow = rows.find((row) => String(row.id) === open);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Penjualan Manual"
        summary="Penjualan di luar marketplace. Pesanan marketplace dibuka dari menu Pesanan."
        actions={
          <>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/outbounds/export", query)} download>
                <Icons.download /> Unduh Excel
              </a>
            </Button>
            <Can ability="outbounds.create">
              <Button asChild variant="primary">
                <Link href="/outbounds/create">
                  <Icons.plus /> Buat Dokumen
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <StatGrid>
        <StatCard label="Draft" value={data ? formatNumber(counts.draft ?? 0) : "…"} hint="Belum diajukan" icon={<Icons.clipboard />} />
        <StatCard label="Menunggu persetujuan" tone={counts.pending ? "warning" : "neutral"} value={data ? formatNumber(counts.pending ?? 0) : "…"} hint="Stok belum berkurang" icon={<Icons.clock />} />
        <StatCard label="Ditolak" tone={counts.rejected ? "danger" : "neutral"} value={data ? formatNumber(counts.rejected ?? 0) : "…"} hint="Perlu diperbaiki" icon={<Icons.circleX />} />
        <StatCard label="Terkirim" tone="success" value={data ? formatNumber(counts.posted ?? 0) : "…"} hint="Stok sudah berkurang" icon={<Icons.circleCheck />} />
      </StatGrid>

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status dokumen"
            value={get("status")}
            onChange={(status) => update({ status })}
            chips={[{ value: "", label: "Semua" }, ...Object.entries(stages).map(([value, stage]) => ({ value, label: stage.label, count: data ? (counts[value] ?? 0) : undefined }))]}
          />
          <Toolbar className="items-end">
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nomor dokumen, penerima, atau resi..." className="min-w-0 flex-1" />
            <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
            <DateRangeFilter label="Tanggal dokumen" value={{ from: get("from"), to: get("to"), range: get("range") }} onChange={(change) => update(change)} className="w-full sm:w-auto" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null, from: null, to: null, range: null, warehouse: null })}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(row) => openOutbound(row.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar penjualan manual"
            empty={
              <EmptyState
                icon={Icons.truck}
                title={filtered ? "Dokumen tidak ditemukan" : "Belum ada dokumen"}
                description={filtered ? "Coba kata kunci, status, atau tanggal lain." : "Buat dokumen penjualan manual untuk mencatat barang yang terjual di luar marketplace."}
                action={
                  !filtered && can("outbounds.create") ? (
                    <Button asChild variant="primary">
                      <Link href="/outbounds/create">
                        <Icons.plus /> Buat Dokumen
                      </Link>
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="dokumen" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? openOutbound(null) : undefined)}
        title={openRow?.code ?? "Detail penjualan manual"}
        breadcrumb={
          <>
            Penjualan Manual <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.code ?? `#${open}`}</span>
          </>
        }
        onExpand={open ? () => router.push(linkHref(`/admin/outbounds/${open}`)) : undefined}
      >
        {open ? <OutboundDetail id={open} onDeleted={() => openOutbound(null)} /> : null}
      </Sheet>
    </div>
  );
}
