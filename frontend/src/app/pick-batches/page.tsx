"use client";

import Link from "next/link";
import { hasManyWarehouses, warehouseFilterDef } from "@/components/domain/warehouse";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { percent, statusTone, type PickBatchRow, type PickBatchesIndex } from "@/components/pick-batches/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterBar } from "@/components/ui/filter-bar";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";

/**
 * Picking gelombang (PickBatchController::index): daftar gelombang, jumlah
 * resi siap masuk gelombang, dan pintu ke stasiun ambil/sortir di HP.
 */
export default function PickBatchesPage() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<PickBatchesIndex>("/admin/pick-batches", query);
  const multi = hasManyWarehouses(data?.warehouses);

  const columns: Column<PickBatchRow>[] = [
    {
      key: "code",
      header: "Gelombang",
      sortKey: "code",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <Link href={`/pick-batches/detail?id=${row.id}`} className="font-mono text-sm font-semibold text-ink underline-offset-4 hover:underline">
            {row.code}
          </Link>
          <p className="mt-0.5 text-xs text-stone-500">
            {formatDateTime(row.created_at)}
            {multi && row.warehouse ? ` · ${row.warehouse.name}` : ""}
            {row.picker ? ` · ${row.picker.name}` : ""}
          </p>
        </div>
      ),
    },
    {
      key: "status",
      header: "Status",
      cell: (row) => (
        <Badge tone={statusTone(row.status)} dot>
          {row.status_label}
        </Badge>
      ),
    },
    {
      key: "orders",
      header: "Pesanan",
      align: "right",
      mobileLabel: "Pesanan",
      cell: (row) => (
        <span className="tabular">
          <span className="font-semibold text-ink">{formatNumber(row.orders_sorted_count)}</span>
          <span className="text-stone-400">/{formatNumber(row.orders_count)}</span>
          <span className="block text-[11px] text-stone-400">tersortir</span>
        </span>
      ),
    },
    {
      key: "picked",
      header: "Diambil",
      align: "right",
      mobileLabel: "Diambil",
      cell: (row) => {
        const total = Number(row.items_sum_quantity ?? 0);
        const picked = Number(row.items_sum_picked_quantity ?? 0);
        return (
          <span className="tabular">
            <span className="font-semibold text-ink">{formatNumber(picked)}</span>
            <span className="text-stone-400">/{formatNumber(total)} unit</span>
            <span className="block text-[11px] text-stone-400">{percent(picked, total)}%</span>
          </span>
        );
      },
    },
    {
      key: "go",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: false,
      mobileLabel: "",
      cell: (row) =>
        row.status === "picking" || row.status === "sorting" ? (
          <Can ability="pick-batches.pick">
            <Button asChild size="sm" variant={row.status === "picking" ? "primary" : "secondary"}>
              <Link href={`/pick-batches/detail/${row.status === "picking" ? "pick" : "sort"}?id=${row.id}`}>
                {row.status === "picking" ? <Icons.scanBarcode /> : <Icons.layers />}
                {row.status === "picking" ? "Ambil" : "Sortir"}
              </Link>
            </Button>
          </Can>
        ) : null,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Picking Gelombang"
        summary="Kumpulkan banyak pesanan jadi satu gelombang: ambil barang sekali jalan urut rak, lalu sortir ke slot per pesanan sebelum QC Kemas."
        actions={
          <Can ability="pick-batches.create">
            <Button asChild variant="primary">
              <Link href={`/pick-batches/create${get("warehouse") ? `?warehouse=${get("warehouse")}` : ""}`}>
                <Icons.plus /> Buat Gelombang
              </Link>
            </Button>
          </Can>
        }
      />

      <StatGrid>
        <StatCard label="Resi siap digelombangkan" value={formatNumber(data?.ready_orders ?? 0)} hint="Stok siap, belum mulai dikemas" tone="brand" href="/pick-batches/create" />
        <StatCard label="Sedang diambil" value={formatNumber(data?.counts.picking ?? 0)} tone={data?.counts.picking ? "warning" : "neutral"} />
        <StatCard label="Sedang disortir" value={formatNumber(data?.counts.sorting ?? 0)} tone={data?.counts.sorting ? "warning" : "neutral"} />
      </StatGrid>

      <Card className="overflow-hidden">
        <FilterBar
          search="Cari kode gelombang, resi, atau nomor pesanan…"
          chips={{
            key: "status",
            chips: [
              { value: "aktif", label: "Berjalan", count: (data?.counts.picking ?? 0) + (data?.counts.sorting ?? 0) },
              { value: "done", label: "Selesai" },
              { value: "cancelled", label: "Dibatalkan" },
            ],
          }}
          filters={[warehouseFilterDef(data?.warehouses), { kind: "date", label: "Tanggal dibuat" }]}
        />
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={data?.batches.data ?? []}
            columns={columns}
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar gelombang picking"
            empty={
              <EmptyState
                icon={Icons.layers}
                title="Belum ada gelombang"
                description="Buat gelombang dari resi yang siap dikemas. Picker mengambil semua barangnya sekali jalan, lalu menyortirnya ke slot per pesanan."
              />
            }
          />
        )}
        <Pagination meta={data?.batches.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="gelombang" />
      </Card>
    </div>
  );
}
