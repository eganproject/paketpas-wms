"use client";

import { hasManyWarehouses, WarehouseFilter, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { AdjustmentSheetBody, type Adjustment } from "@/components/adjustments/adjustment-detail";
import { DateRangeFilter, StatusBadge } from "@/components/adjustments/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface AdjustmentsIndex {
  adjustments: Paginated<Adjustment>;
  warehouses?: WarehouseOption[];
  reasons: string[];
}

const BUCKETS = [
  { value: "good", label: "Stok layak jual" },
  { value: "damaged", label: "Stok karantina" },
];

const STATUSES = [
  { value: "draft", label: "Draft" },
  { value: "pending", label: "Menunggu" },
  { value: "posted", label: "Disesuaikan" },
  { value: "rejected", label: "Ditolak" },
];

function Difference({ a }: { a: Adjustment }) {
  return (
    <span className="tabular">
      <span className="font-semibold text-emerald-600">+{formatNumber(a.increase_quantity)}</span>
      <span className="text-stone-300"> / </span>
      <span className="font-semibold text-red-600">-{formatNumber(a.decrease_quantity)}</span>
    </span>
  );
}

export default function AdjustmentsPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<AdjustmentsIndex>("/admin/adjustments", query);
  const remove = useAdminAction({ followRedirect: false });

  const rows = data?.adjustments.data ?? [];
  const meta = data?.adjustments.meta;
  const filtered = ["search", "status", "reason", "bucket", "from", "to", "warehouse"].some((k) => get(k));
  const openRow = rows.find((r) => String(r.id) === open);
  const openDoc = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  const onDelete = async (a: Adjustment) => {
    const ok = await confirm({ title: "Hapus dokumen ini?", description: `Draft ${a.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/adjustments/${a.id}` }, { onSuccess: () => openDoc(null) });
  };

  const columns: Column<Adjustment>[] = [
    {
      key: "date",
      header: "Dokumen",
      sortKey: "date",
      primary: true,
      cell: (a) => (
        <div>
          <p className="font-mono text-sm font-medium text-ink">{a.code}</p>
          {hasManyWarehouses(data?.warehouses) && a.warehouse ? <p className="truncate text-xs text-stone-500">{a.warehouse.name}</p> : null}
          <p className="text-xs text-stone-400">{formatDate(a.date)}</p>
        </div>
      ),
    },
    {
      key: "reason",
      header: "Alasan",
      sortKey: "reason",
      cell: (a) => (
        <div className="min-w-0">
          <p className="flex flex-wrap items-center gap-1.5 text-sm text-stone-800">
            {a.reason}
            {a.is_for_damaged ? <Badge tone="danger">Stok karantina</Badge> : null}
          </p>
          {a.note ? <p className="max-w-xs truncate text-[11px] text-stone-400">{a.note}</p> : null}
        </div>
      ),
    },
    { key: "items", header: "Baris", sortKey: "items", align: "right", cell: (a) => <span className="text-stone-600 tabular">{formatNumber(a.items_count)}</span> },
    {
      key: "difference",
      header: <span title="Total perubahan stok dari penyesuaian ini. Minus berarti stok dikurangi.">Selisih</span>,
      mobileLabel: "Selisih",
      align: "right",
      cell: (a) => <Difference a={a} />,
    },
    { key: "status", header: "Status", sortKey: "status", cell: (a) => <StatusBadge doc={a} /> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (a) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <Button asChild variant="ghost" size="icon-sm" aria-label={`Detail ${a.code}`}>
            <Link href={`/adjustments/detail?id=${a.id}`}>
              <Icons.eye />
            </Link>
          </Button>
          {can("adjustments.update") && a.is_editable ? (
            <Button asChild variant="ghost" size="icon-sm" aria-label={`Ubah ${a.code}`}>
              <Link href={`/adjustments/detail/edit?id=${a.id}`}>
                <Icons.pencil />
              </Link>
            </Button>
          ) : null}
          {can("adjustments.delete") && a.is_editable ? (
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${a.code}`} className="hover:text-red-600" onClick={() => onDelete(a)}>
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
        title="Penyesuaian Stok"
        summary="Selaraskan saldo tercatat dengan hasil hitung fisik di rak."
        actions={
          <>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/adjustments/export", query)} download title="Unduh dokumen penyesuaian dan selisih per barang sesuai saringan yang aktif">
                <Icons.download /> Unduh Excel
              </a>
            </Button>
            <Can ability="adjustments.create">
              <Button asChild>
                <Link href="/adjustments/create">
                  <Icons.plus /> Buat Penyesuaian
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nomor dokumen, alasan, atau catatan..." className="min-w-0 flex-1" />
            <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
            <div className="grid grid-cols-2 gap-2 sm:flex">
              <Select aria-label="Alasan" value={get("reason")} onChange={(e) => update({ reason: e.target.value })} placeholder="Semua alasan" options={(data?.reasons ?? []).map((r) => ({ value: r, label: r }))} className="sm:w-48" />
              <Select aria-label="Saldo" value={get("bucket")} onChange={(e) => update({ bucket: e.target.value })} placeholder="Semua saldo" options={BUCKETS} className="sm:w-40" />
              <Select aria-label="Status" value={get("status")} onChange={(e) => update({ status: e.target.value })} placeholder="Semua status" options={STATUSES} className="col-span-2 sm:w-36" />
            </div>
          </Toolbar>
          <div className="flex flex-wrap items-end justify-between gap-3">
            <DateRangeFilter label="Tanggal penyesuaian" get={get} update={update} />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null, reason: null, bucket: null, from: null, to: null, range: null, warehouse: null })}>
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
            rowKey={(a) => a.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(a) => openDoc(a.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : { key: "date", direction: "desc" }}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar penyesuaian stok"
            empty={
              <EmptyState
                icon={Icons.sliders}
                title="Belum ada penyesuaian"
                description="Buat dokumen penyesuaian setelah menghitung fisik barang di gudang."
                action={
                  can("adjustments.create") ? (
                    <Button asChild>
                      <Link href="/adjustments/create">
                        <Icons.plus /> Buat Penyesuaian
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
        onOpenChange={(value) => (!value ? openDoc(null) : undefined)}
        title={openRow?.code ?? "Detail penyesuaian"}
        description={openRow ? `${formatDate(openRow.date)} · ${openRow.bucket_label} · ${openRow.reason}` : undefined}
        breadcrumb={
          <>
            Penyesuaian Stok <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.code ?? `#${open}`}</span>
          </>
        }
        wide
        onExpand={open ? () => router.push(`/adjustments/detail?id=${open}`) : undefined}
      >
        {open ? <AdjustmentSheetBody id={open} /> : null}
      </Sheet>
    </div>
  );
}
