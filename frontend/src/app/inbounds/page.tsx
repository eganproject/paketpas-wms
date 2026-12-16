"use client";

import { hasManyWarehouses, WarehouseFilter } from "@/components/domain/warehouse";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { DateRangeFilter } from "@/components/inbounds/date-range-filter";
import { InboundDetail, InboundStatusBadge } from "@/components/inbounds/inbound-detail";
import { asRecord, type InboundRow, type InboundsIndex } from "@/components/inbounds/types";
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

export default function InboundsPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<InboundsIndex>("/admin/inbounds", query);
  const action = useAdminAction({ followRedirect: false });

  const rows = data?.inbounds.data ?? [];
  const meta = data?.inbounds.meta;
  const counts = asRecord(data?.status_counts);
  const filtered = FILTER_KEYS.some((key) => get(key));
  const openInbound = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  const remove = async (inbound: InboundRow) => {
    const ok = await confirm({ title: "Hapus dokumen ini?", description: `Draft ${inbound.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (!ok) return;
    action.mutate({ method: "DELETE", path: `/admin/inbounds/${inbound.id}` });
  };

  const columns: Column<InboundRow>[] = [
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
      key: "supplier",
      header: "Pemasok",
      sortKey: "supplier",
      mobileLabel: "Pemasok",
      cell: (row) => (
        <div className="min-w-0">
          <p className="truncate text-sm text-stone-800">{row.supplier?.name || "—"}</p>
          {row.reference ? <p className="font-mono text-xs text-stone-500">{row.reference}</p> : null}
        </div>
      ),
    },
    { key: "items", header: "Baris", sortKey: "items", align: "right", hideOnMobile: true, cell: (row) => <span className="tabular text-stone-600">{formatNumber(row.items_count)}</span> },
    {
      key: "quantity",
      header: "Total Unit",
      sortKey: "quantity",
      align: "right",
      mobileLabel: "Total unit",
      cell: (row) => <span className="tabular font-semibold text-ink">{formatNumber(row.total_quantity ?? row.items_sum_quantity)}</span>,
    },
    { key: "status", header: "Status", sortKey: "status", cell: (row) => <InboundStatusBadge inbound={row} /> },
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
              { label: "Lihat detail", icon: <Icons.eye />, onSelect: () => router.push(linkHref(`/admin/inbounds/${row.id}`)) },
              { label: "Ubah", icon: <Icons.pencil />, onSelect: () => router.push(linkHref(`/admin/inbounds/${row.id}/edit`)), hidden: !(can("inbounds.update") && row.is_editable) },
              { label: "Hapus", icon: <Icons.trash />, danger: true, separatorBefore: true, onSelect: () => remove(row), hidden: !(can("inbounds.delete") && row.is_editable) },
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
        title="Penerimaan Barang"
        summary="Dokumen penerimaan barang dari pemasok ke gudang."
        actions={
          <>
            <Can ability="inbounds.export">
              <Button asChild variant="secondary">
                <a href={buildUrl("/admin/inbounds/export", query)} download>
                  <Icons.download /> Unduh Excel
                </a>
              </Button>
            </Can>
            <Can ability="inbounds.create">
              <Button asChild variant="primary">
                <Link href="/inbounds/create">
                  <Icons.plus /> Buat Dokumen
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <StatGrid>
        <StatCard label="Draft" value={data ? formatNumber(counts.draft ?? 0) : "…"} hint="Belum diajukan" icon={<Icons.clipboard />} />
        <StatCard label="Menunggu persetujuan" tone={counts.pending ? "warning" : "neutral"} value={data ? formatNumber(counts.pending ?? 0) : "…"} hint="Stok belum bertambah" icon={<Icons.clock />} />
        <StatCard label="Ditolak" tone={counts.rejected ? "danger" : "neutral"} value={data ? formatNumber(counts.rejected ?? 0) : "…"} hint="Perlu diperbaiki" icon={<Icons.circleX />} />
        <StatCard label="Diposting" tone="success" value={data ? formatNumber(counts.posted ?? 0) : "…"} hint="Stok sudah bertambah" icon={<Icons.circleCheck />} />
      </StatGrid>

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status dokumen"
            value={get("status")}
            onChange={(status) => update({ status })}
            chips={[
              { value: "", label: "Semua" },
              { value: "draft", label: "Draft", count: data ? (counts.draft ?? 0) : undefined },
              { value: "pending", label: "Menunggu", count: data ? (counts.pending ?? 0) : undefined },
              { value: "rejected", label: "Ditolak", count: data ? (counts.rejected ?? 0) : undefined },
              { value: "posted", label: "Diposting", count: data ? (counts.posted ?? 0) : undefined },
            ]}
          />
          <Toolbar className="items-end">
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nomor dokumen, pemasok, atau referensi..." className="min-w-0 flex-1" />
            <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
            <DateRangeFilter
              label="Tanggal penerimaan"
              value={{ from: get("from"), to: get("to"), range: get("range") }}
              onChange={(change) => update(change)}
              className="w-full sm:w-auto"
            />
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
            onRowClick={(row) => openInbound(row.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar dokumen penerimaan barang"
            empty={
              <EmptyState
                icon={Icons.packageOpen}
                title={filtered ? "Dokumen tidak ditemukan" : "Belum ada dokumen"}
                description={filtered ? "Coba kata kunci, status, atau tanggal lain." : "Buat dokumen penerimaan barang untuk menambah stok gudang."}
                action={
                  !filtered && can("inbounds.create") ? (
                    <Button asChild variant="primary">
                      <Link href="/inbounds/create">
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
        onOpenChange={(value) => (!value ? openInbound(null) : undefined)}
        title={openRow?.code ?? "Detail penerimaan barang"}
        breadcrumb={
          <>
            Penerimaan Barang <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.code ?? `#${open}`}</span>
          </>
        }
        onExpand={open ? () => router.push(linkHref(`/admin/inbounds/${open}`)) : undefined}
      >
        {open ? <InboundDetail id={open} onDeleted={() => openInbound(null)} /> : null}
      </Sheet>
    </div>
  );
}
