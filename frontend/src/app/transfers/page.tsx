"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { WarehouseFilter } from "@/components/domain/warehouse";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { DateRangeFilter } from "@/components/inbounds/date-range-filter";
import { TransferDetail, TransferStatusBadge } from "@/components/transfers/transfer-detail";
import type { TransferRow, TransfersIndex } from "@/components/transfers/types";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";

const FILTER_KEYS = ["search", "status", "from", "to", "range", "warehouse"] as const;

/** Daftar dokumen pindah stok antar gudang (StockTransferController::index). */
export default function TransfersPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<TransfersIndex>("/admin/transfers", query);

  const rows = data?.transfers.data ?? [];
  const meta = data?.transfers.meta;
  const filtered = FILTER_KEYS.some((key) => get(key));
  const openTransfer = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  const columns: Column<TransferRow>[] = [
    {
      key: "code",
      header: "Dokumen",
      sortKey: "date",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <p className="font-mono text-sm font-semibold text-ink">{row.code}</p>
          <p className="mt-0.5 text-xs text-stone-500">{formatDate(row.date)}</p>
        </div>
      ),
    },
    {
      key: "route",
      header: "Asal → Tujuan",
      mobileLabel: "Rute",
      cell: (row) => (
        <p className="flex min-w-0 flex-wrap items-center gap-1.5 text-sm text-stone-800">
          <span className="truncate">{row.from_warehouse?.name ?? "-"}</span>
          <Icons.arrowLeftRight className="size-3.5 shrink-0 text-stone-400" aria-label="ke" />
          <span className="truncate">{row.to_warehouse?.name ?? "-"}</span>
        </p>
      ),
    },
    { key: "items", header: "Baris", align: "right", hideOnMobile: true, cell: (row) => <span className="tabular text-stone-600">{formatNumber(row.items_count ?? 0)}</span> },
    {
      key: "quantity",
      header: "Total Unit",
      sortKey: "quantity",
      align: "right",
      mobileLabel: "Total unit",
      cell: (row) => <span className="tabular font-semibold text-ink">{formatNumber(Number(row.items_sum_quantity ?? 0))}</span>,
    },
    { key: "status", header: "Status", sortKey: "status", cell: (row) => <TransferStatusBadge transfer={row} /> },
  ];

  const openRow = rows.find((row) => String(row.id) === open);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pindah Stok"
        summary="Dokumen perpindahan stok antar gudang. Total stok tetap, hanya lokasinya yang berubah."
        actions={
          <Can ability="transfers.create">
            <Button asChild variant="primary">
              <Link href="/transfers/create">
                <Icons.plus /> Buat Pindah Stok
              </Link>
            </Button>
          </Can>
        }
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status dokumen"
            value={get("status")}
            onChange={(status) => update({ status })}
            chips={[
              { value: "", label: "Semua" },
              { value: "draft", label: "Draf" },
              { value: "posted", label: "Diproses" },
            ]}
          />
          <Toolbar className="items-end">
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nomor dokumen, SKU, atau nama barang..." className="min-w-0 flex-1" />
            <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
            <DateRangeFilter label="Tanggal" value={{ from: get("from"), to: get("to"), range: get("range") }} onChange={(change) => update(change)} className="w-full sm:w-auto" />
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
            onRowClick={(row) => openTransfer(row.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar dokumen pindah stok"
            empty={
              <EmptyState
                icon={Icons.warehouse}
                title={filtered ? "Dokumen tidak ditemukan" : "Belum ada pindah stok"}
                description={filtered ? "Coba kata kunci, status, gudang, atau tanggal lain." : "Pindahkan stok antar gudang supaya saldo tiap gudang sesuai barang di raknya."}
                action={
                  !filtered && can("transfers.create") ? (
                    <Button asChild variant="primary">
                      <Link href="/transfers/create">
                        <Icons.plus /> Buat Pindah Stok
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
        onOpenChange={(value) => (!value ? openTransfer(null) : undefined)}
        title={openRow?.code ?? "Detail pindah stok"}
        breadcrumb={
          <>
            Pindah Stok <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.code ?? `#${open}`}</span>
          </>
        }
        onExpand={open ? () => router.push(linkHref(`/admin/transfers/${open}`)) : undefined}
      >
        {open ? <TransferDetail id={open} onDeleted={() => openTransfer(null)} /> : null}
      </Sheet>
    </div>
  );
}
