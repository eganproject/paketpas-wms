"use client";

import { hasManyWarehouses, WarehouseFilter, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { DateRangeFilter, StatusBadge } from "@/components/adjustments/shared";
import type { Opname } from "@/components/opnames/types";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

const STATUSES = [
  { value: "draft", label: "Sedang dihitung" },
  { value: "pending", label: "Menunggu persetujuan" },
  { value: "posted", label: "Selesai" },
  { value: "rejected", label: "Ditolak" },
];

function Progress({ o }: { o: Opname }) {
  const total = Number(o.items_count ?? 0);
  const counted = Number(o.counted_items_count ?? 0);
  const pct = total > 0 ? Math.round((counted / total) * 100) : 0;
  return (
    <div className="flex items-center gap-3">
      <div className="h-1.5 w-24 overflow-hidden rounded-full bg-stone-100 sm:w-28" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100} aria-label={`${counted} dari ${total} SKU dihitung`}>
        <div className={cn("h-full rounded-full", pct === 100 ? "bg-emerald-500" : "bg-blue-500")} style={{ width: `${pct}%` }} />
      </div>
      <span className="text-xs font-medium text-stone-600 tabular">
        {formatNumber(counted)}/{formatNumber(total)}
      </span>
    </div>
  );
}

export default function OpnamesPage() {
  const router = useRouter();
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<{ opnames: Paginated<Opname>; warehouses?: WarehouseOption[] }>("/admin/opnames", query);
  const remove = useAdminAction({ followRedirect: false });

  const rows = data?.opnames.data ?? [];
  const filtered = ["search", "status", "from", "to", "warehouse"].some((k) => get(k));

  const onDelete = async (o: Opname) => {
    const ok = await confirm({ title: "Hapus sesi ini?", description: `Sesi ${o.code} beserta seluruh hitungannya akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/opnames/${o.id}` });
  };

  const columns: Column<Opname>[] = [
    {
      key: "date",
      header: "Sesi",
      sortKey: "date",
      primary: true,
      cell: (o) => (
        <div>
          <p className="font-mono text-sm font-medium text-ink">{o.code}</p>
          {hasManyWarehouses(data?.warehouses) && o.warehouse ? <p className="truncate text-xs text-stone-500">{o.warehouse.name}</p> : null}
          <p className="text-xs text-stone-400">{formatDate(o.date)}</p>
        </div>
      ),
    },
    {
      key: "scope",
      header: <span title="Barang yang dihitung di sesi ini: semua barang atau sebagian (mis. kategori tertentu).">Cakupan</span>,
      mobileLabel: "Cakupan",
      sortKey: "scope",
      cell: (o) => (
        <div>
          <p className="text-sm text-stone-800">{o.scope_label}</p>
          <p className="text-[11px] text-stone-400">{formatNumber(o.items_count)} SKU dipotret</p>
        </div>
      ),
    },
    {
      key: "progress",
      header: <span title="Berapa barang yang sudah dihitung dibanding seluruh barang di sesi.">Progres Hitung</span>,
      mobileLabel: "Progres",
      sortKey: "progress",
      cell: (o) => <Progress o={o} />,
    },
    { key: "status", header: "Status", sortKey: "status", cell: (o) => <StatusBadge doc={o} /> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (o) => (
        <div className="flex flex-wrap items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          {o.is_editable && can("opnames.update") ? (
            <>
              <Button asChild size="sm">
                <Link href={`/opnames/detail/station?id=${o.id}`}>
                  <Icons.search /> Hitung
                </Link>
              </Button>
              <Button asChild size="sm" variant="ghost">
                <Link href={`/opnames/detail?id=${o.id}`}>
                  <Icons.eye /> Daftar
                </Link>
              </Button>
            </>
          ) : (
            <Button asChild size="sm">
              <Link href={`/opnames/detail?id=${o.id}`}>
                {o.is_editable ? <Icons.pencil /> : <Icons.eye />} {o.is_editable ? "Hitung" : "Lihat"}
              </Link>
            </Button>
          )}
          {can("opnames.export") && !o.is_editable ? (
            <Button asChild variant="ghost" size="icon-sm">
              <a href={`/admin/opnames/${o.id}/export`} download title="Export hasil ke Excel" aria-label={`Export hasil ${o.code} ke Excel`}>
                <Icons.spreadsheet />
              </a>
            </Button>
          ) : null}
          {can("opnames.delete") && o.is_editable ? (
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${o.code}`} className="hover:text-red-600" onClick={() => onDelete(o)}>
              <Icons.trash />
            </Button>
          ) : null}
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Stok Opname"
        summary="Sesi penghitungan fisik barang di rak, lengkap dengan selisihnya."
        actions={
          <Can ability="opnames.create">
            <Button asChild>
              <Link href="/opnames/create">
                <Icons.plus /> Buka Sesi Opname
              </Link>
            </Button>
          </Can>
        }
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nomor sesi, cakupan, atau catatan..." className="min-w-0 flex-1" />
            <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
            <Select aria-label="Status" value={get("status")} onChange={(e) => update({ status: e.target.value })} placeholder="Semua status" options={STATUSES} className="sm:w-48" />
          </Toolbar>
          <div className="flex flex-wrap items-end justify-between gap-3">
            <DateRangeFilter label="Tanggal opname" get={get} update={update} />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null, from: null, to: null, range: null, warehouse: null })}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </div>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(o) => o.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(o) => router.push(`/opnames/detail?id=${o.id}`)}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : { key: "date", direction: "desc" }}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar sesi opname"
            empty={
              <EmptyState
                icon={Icons.clipboardCheck}
                title="Belum ada sesi opname"
                description="Buka sesi untuk menghitung fisik barang di rak dan menemukan selisihnya."
                action={
                  can("opnames.create") ? (
                    <Button asChild>
                      <Link href="/opnames/create">
                        <Icons.plus /> Buka Sesi Opname
                      </Link>
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={data?.opnames.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="sesi" />
      </Card>
    </div>
  );
}
