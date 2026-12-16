"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { ImportTabs } from "@/components/imports/import-tabs";
import { sourceLabel, type ShipmentImportRow } from "@/components/imports/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useSort } from "@/components/orders/use-sort";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface BatchesData {
  imports: Paginated<ShipmentImportRow>;
}

export default function ImportBatchesPage() {
  const router = useRouter();
  const { query, update } = useQueryState();
  const { sort, onSortChange } = useSort(["date", "desc"], ["orders", "items", "unmatched", "date"]);
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<BatchesData>("/admin/imports/batches", query);
  const action = useAdminAction({ followRedirect: false });
  const rows = data?.imports.data ?? [];

  const remove = async (batch: ShipmentImportRow) => {
    const ok = await confirm({ title: "Hapus data import ini?", description: `Seluruh ${formatNumber(batch.order_count)} resi dari berkas ini akan ikut terhapus.`, confirmLabel: "Hapus", danger: true });
    if (ok) action.mutate({ method: "DELETE", path: `/admin/imports/${batch.id}` });
  };

  const columns: Column<ShipmentImportRow>[] = [
    {
      key: "file",
      header: "Berkas",
      sortKey: "file",
      primary: true,
      cell: (b) => (
        <div className="min-w-0">
          <p className="max-w-xs truncate font-medium text-ink">{b.filename}</p>
          <p className="text-[11px] text-stone-400">{sourceLabel(b.source)}</p>
        </div>
      ),
    },
    {
      key: "orders",
      header: <span title="Jumlah resi yang terbaca dari berkas ini.">Resi</span>,
      sortKey: "orders",
      align: "right",
      mobileLabel: "Resi",
      cell: (b) => (
        <div>
          <p className="font-semibold tabular text-ink">{formatNumber(b.order_count)}</p>
          {b.failed_row_count > 0 ? (
            <a href={`/admin/imports/${b.id}/failures`} download onClick={(e) => e.stopPropagation()} className="text-[11px] font-medium text-red-600 hover:underline" title="Unduh baris yang gagal diimport">
              {formatNumber(b.failed_row_count)} gagal
            </a>
          ) : null}
        </div>
      ),
    },
    { key: "items", header: <span title="Jumlah baris barang (SKU) dari berkas ini.">Baris</span>, sortKey: "items", align: "right", mobileLabel: "Baris", cell: (b) => <span className="tabular text-stone-600">{formatNumber(b.item_count)}</span> },
    {
      key: "unmatched",
      header: <span title="Apakah semua SKU di berkas sudah terdaftar di master barang.">SKU</span>,
      sortKey: "unmatched",
      mobileLabel: "SKU",
      cell: (b) =>
        b.unmatched_sku_count > 0 ? (
          <Badge tone="warning">
            <Icons.warning className="size-3" aria-hidden="true" /> {formatNumber(b.unmatched_sku_count)} belum cocok
          </Badge>
        ) : (
          <Badge tone="success">
            <Icons.circleCheck className="size-3" aria-hidden="true" /> Cocok semua
          </Badge>
        ),
    },
    {
      key: "date",
      header: "Diimport",
      sortKey: "date",
      mobileLabel: "Diimport",
      cell: (b) => (
        <div>
          <p className="text-xs text-stone-600">{formatDateTime(b.created_at)}</p>
          <p className="text-[11px] text-stone-400">{b.user?.name ?? "—"}</p>
        </div>
      ),
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (b) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <Button asChild variant="ghost" size="icon-sm">
            <Link href={`/imports/detail?id=${b.id}`} aria-label={`Detail ${b.filename}`} title="Detail">
              <Icons.eye />
            </Link>
          </Button>
          {can("imports.delete") ? (
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${b.filename}`} title="Hapus" onClick={() => remove(b)} className="text-red-600 hover:bg-red-50">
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
        title="Import Resi"
        summary="Data resi hasil ekspor TikTok Shop dan Shopee yang dipakai saat QC Kemas dan retur."
        actions={
          <Can ability="imports.create">
            <Button asChild variant="primary">
              <Link href="/imports/create">
                <Icons.plus /> Unggah Berkas Resi
              </Link>
            </Button>
          </Can>
        }
      />
      <ImportTabs current="batches" batchCount={data?.imports.meta.total} />
      <Card className="overflow-hidden">
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(b) => b.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(b) => router.push(`/imports/detail?id=${b.id}`)}
            sort={sort}
            onSortChange={onSortChange}
            caption="Riwayat berkas import"
            empty={<EmptyState icon={Icons.history} title="Belum ada riwayat import" description="Berkas yang Anda import akan tercatat di sini." />}
          />
        )}
        <Pagination meta={data?.imports.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="berkas" />
      </Card>
    </div>
  );
}
