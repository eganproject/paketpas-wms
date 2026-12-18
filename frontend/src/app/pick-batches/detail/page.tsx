"use client";

import Link from "next/link";
import { BackLink, useDocumentPage } from "@/components/adjustments/shared";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { SlotGrid } from "@/components/pick-batches/sort-station";
import { percent, statusTone, type BatchState } from "@/components/pick-batches/types";
import { Alert, EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

/** Detail gelombang (PickBatchController::show): daftar ambil, slot, sisa. */
export default function PickBatchDetailPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useDocumentPage<BatchState>(id ? `/admin/pick-batches/${id}` : null);
  const action = useAdminAction();
  const confirm = useConfirm();

  if (!id) return <EmptyState title="Gelombang tidak dipilih" description="Buka gelombang dari daftar Picking Gelombang." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;

  const { batch, progress } = data;
  const active = batch.status === "picking" || batch.status === "sorting";

  const cancel = async () => {
    if (
      !(await confirm({
        title: `Batalkan ${batch.code}?`,
        description: "Pesanan kembali ke antrean biasa. Barang yang sudah diambil harus dikembalikan ke raknya.",
        confirmLabel: "Batalkan gelombang",
        danger: true,
      }))
    )
      return;
    action.mutate({ method: "POST", path: `/admin/pick-batches/${batch.id}/cancel` });
  };

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/pick-batches" label="Picking Gelombang" />}
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono">{batch.code}</span>
            <Badge tone={statusTone(batch.status)} dot>
              {batch.status_label}
            </Badge>
          </span>
        }
        summary={`${formatNumber(progress.orders)} pesanan · ${formatNumber(progress.quantity)} unit · dibuat ${formatDateTime(batch.created_at)}${batch.warehouse ? ` · ${batch.warehouse.name}` : ""}`}
        actions={
          <div className="flex flex-wrap gap-2">
            {active ? (
              <Can ability="pick-batches.pick">
                <Button asChild variant="primary">
                  <Link href={`/pick-batches/detail/${batch.status === "picking" ? "pick" : "sort"}?id=${batch.id}`}>
                    {batch.status === "picking" ? <Icons.scanBarcode /> : <Icons.layers />}
                    {batch.status === "picking" ? "Lanjut ambil" : "Lanjut sortir"}
                  </Link>
                </Button>
              </Can>
            ) : null}
            {active ? (
              <Can ability="pick-batches.create">
                <Button variant="ghost" onClick={cancel} loading={action.isPending}>
                  <Icons.ban /> Batalkan
                </Button>
              </Can>
            ) : null}
          </div>
        }
      />

      <StatGrid>
        <StatCard label="Diambil" value={`${percent(progress.picked, progress.quantity)}%`} hint={`${formatNumber(progress.picked)} dari ${formatNumber(progress.quantity)} unit`} />
        <StatCard label="Kurang di rak" value={formatNumber(progress.short)} tone={progress.short ? "danger" : "neutral"} hint="unit tidak ditemukan" />
        <StatCard
          label="Pesanan lengkap"
          value={`${formatNumber(progress.orders_sorted)}/${formatNumber(progress.orders)}`}
          tone={progress.orders > 0 && progress.orders_sorted === progress.orders ? "success" : "neutral"}
          hint="siap QC Kemas"
        />
        <StatCard label="Pesanan batal" value={formatNumber(progress.orders_cancelled)} tone={progress.orders_cancelled ? "warning" : "neutral"} hint="sisihkan barangnya" />
      </StatGrid>

      {data.leftovers.length && batch.status !== "picking" ? (
        <Alert tone="warning" title="Barang sisa di meja sortir, kembalikan ke rak">
          {data.leftovers.map((row) => `${row.sku} ${row.quantity} ${row.unit ?? ""}${row.locations ? ` (${row.locations})` : ""}`).join(", ")}
        </Alert>
      ) : null}

      <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <div className="space-y-5">
          <SlotGrid orders={data.orders} />
          <Card className="overflow-hidden">
            <CardHeader title="Daftar ambil" description="Urut jalur rak. Stok gudang dan rak dipotong saat Serah Terima." />
            <ul className="divide-y divide-line">
              {data.items.map((item) => (
                <li key={item.id} className="flex items-center gap-3 px-4 py-2.5 text-sm">
                  <span className="w-6 shrink-0 text-right text-xs text-stone-400 tabular">{item.sequence}</span>
                  <span className="w-24 shrink-0 font-mono text-xs font-semibold text-ink">{item.location_code ?? "Belum di rak"}</span>
                  <div className="min-w-0 flex-1">
                    <Link href={`/products/detail?id=${item.product_id}`} className="block truncate font-mono text-xs text-ink hover:underline">
                      {item.sku}
                    </Link>
                    <p className="truncate text-[11px] text-stone-500">{item.name}</p>
                  </div>
                  <span className={cn("shrink-0 text-right text-xs tabular", item.remaining === 0 && !item.short_quantity && "text-emerald-700")}>
                    <span className="font-semibold">{item.picked_quantity}</span>/{item.quantity} {item.unit}
                    {item.short_quantity ? <span className="block text-[11px] text-red-600">kurang {item.short_quantity}</span> : null}
                  </span>
                </li>
              ))}
            </ul>
          </Card>
        </div>
        <Card className="h-fit">
          <CardHeader title="Keterangan" />
          <CardBody>
            <DescriptionList
              items={[
                { label: "Dibuat oleh", value: batch.user?.name ?? "-" },
                { label: "Picker", value: batch.picker?.name ?? "-" },
                { label: "Penyortir", value: batch.sorter?.name ?? "-" },
                { label: "Selesai ambil", value: formatDateTime(batch.picked_at) },
                { label: "Selesai", value: formatDateTime(batch.completed_at), hidden: !batch.completed_at },
                { label: "Dibatalkan", value: formatDateTime(batch.cancelled_at), hidden: !batch.cancelled_at },
                { label: "Catatan", value: batch.note ?? "-" },
              ]}
            />
          </CardBody>
        </Card>
      </div>
    </div>
  );
}
