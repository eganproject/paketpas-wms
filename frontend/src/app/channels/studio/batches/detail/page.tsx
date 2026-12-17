"use client";

import Link from "next/link";
import { MarketplaceMark } from "@/components/channels/shared";
import { BatchProgress } from "@/components/channels/studio/panels";
import { BATCH_TONES, ITEM_TONES, type BatchRow } from "@/components/channels/studio/types";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { FilterBar } from "@/components/ui/filter-bar";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface ItemRow {
  id: number;
  source_ref: string;
  source_label: string | null;
  status: string;
  message: string | null;
  target_external_product_id: string | null;
  attempts: number;
  processed_at: string | null;
}

interface BatchDetail {
  batch: BatchRow;
  items: Paginated<ItemRow>;
  statusLabels: Record<string, string>;
  canPublish: boolean;
}

export default function ListingBatchPage() {
  const { query, get, update } = useQueryState();
  const id = get("id");
  const retry = useAdminAction({ followRedirect: false });
  const { data, isLoading, error, refetch } = useAdminPage<BatchDetail>(id ? `/admin/channels/studio/batches/${id}` : null, query, { refetchInterval: 4000 });

  const back = (
    <Link href="/channels/studio?tab=riwayat" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
      <Icons.arrowLeft className="size-4" /> Riwayat salin produk
    </Link>
  );

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-5">
        <PageHeader title="Kiriman salin produk" back={back} />
        <PageSkeleton />
      </div>
    );
  }

  const { batch } = data;
  const columns: Column<ItemRow>[] = [
    {
      key: "product",
      header: "Produk",
      primary: true,
      cell: (r) => (
        <div className="min-w-0">
          <p className="truncate text-sm font-medium text-ink">{r.source_label ?? r.source_ref}</p>
          {r.message ? <p className={r.status === "failed" ? "text-xs text-red-600" : "text-xs text-stone-500"}>{r.message}</p> : null}
        </div>
      ),
    },
    { key: "status", header: "Hasil", cell: (r) => <Badge tone={ITEM_TONES[r.status] ?? "neutral"}>{data.statusLabels[r.status] ?? r.status}</Badge> },
    { key: "external", header: "ID di toko", cell: (r) => (r.target_external_product_id ? <span className="font-mono text-sm">{r.target_external_product_id}</span> : "—") },
    { key: "time", header: "Diproses", hideOnMobile: true, cell: (r) => (r.processed_at ? formatDateTime(r.processed_at) : "—") },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        back={back}
        title={`${batch.mode_label} #${batch.id}`}
        summary={
          <span className="inline-flex flex-wrap items-center gap-1.5">
            {batch.source_account ? batch.source_account.name : "Paketpas"} →
            <MarketplaceMark channel={batch.target_account?.channel} /> {batch.target_account?.name ?? "-"} · {formatDateTime(batch.created_at)}
            {batch.creator ? ` · ${batch.creator.name}` : ""}
          </span>
        }
        actions={
          data.canPublish && batch.failed > 0 ? (
            <Button variant="secondary" loading={retry.isPending} onClick={() => retry.mutate({ method: "POST", path: `/admin/channels/studio/batches/${batch.id}/retry` })}>
              <Icons.refresh /> Ulangi {batch.failed} yang gagal
            </Button>
          ) : undefined
        }
      />

      <Card className="flex flex-wrap items-center gap-4 p-4">
        <Badge tone={BATCH_TONES[batch.status] ?? "neutral"}>{batch.status_label}</Badge>
        <div className="min-w-0 flex-1">
          <BatchProgress batch={batch} />
        </div>
      </Card>

      <Card className="space-y-3 p-3 sm:p-4">
        <FilterBar search="Nama produk" chips={{ key: "status", label: "Hasil", chips: Object.entries(data.statusLabels).map(([value, label]) => ({ value, label })) }} filters={[]} />
      </Card>

      <Card className="overflow-hidden">
        {data.items.data.length === 0 ? (
          <EmptyState icon={Icons.package} title="Tidak ada produk yang cocok" />
        ) : (
          <>
            <DataTable rows={data.items.data} columns={columns} rowKey={(r) => r.id} caption="Hasil per produk" />
            <Pagination meta={data.items.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="produk" />
          </>
        )}
      </Card>
    </div>
  );
}
