"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { ShipmentOrderCard } from "@/components/imports/shipment-order-card";
import type { ShipmentImportRow } from "@/components/imports/types";
import type { ShipmentOrderRow } from "@/components/orders/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface ImportShow {
  import: ShipmentImportRow;
  orders: Paginated<ShipmentOrderRow>;
}

function title(column: string) {
  return column
    .replace(/_/g, " ")
    .replace(/\b\w/g, (c) => c.toUpperCase());
}

export default function ImportDetailPage() {
  const router = useRouter();
  const { query, id, update } = useQueryState();
  const confirm = useConfirm();
  const { data, isLoading, error, refetch } = useAdminPage<ImportShow>(id ? `/admin/imports/${id}` : null, query);
  const action = useAdminAction({
    followRedirect: false,
    onSuccess: (result) => {
      if (typeof result.redirect === "string" && result.redirect.includes("/admin/imports/batches")) router.push("/imports/batches");
    },
  });

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const batch = data.import;
  const orders = data.orders.data;
  const failuresHref = `/admin/imports/${batch.id}/failures`;

  const remove = async () => {
    const ok = await confirm({ title: "Hapus data import ini?", description: `Seluruh ${formatNumber(batch.order_count)} resi dari berkas ini akan ikut terhapus.`, confirmLabel: "Hapus", danger: true });
    if (ok) action.mutate({ method: "DELETE", path: `/admin/imports/${batch.id}` });
  };

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/imports/batches" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" aria-hidden="true" /> Riwayat Import
          </Link>
        }
        title={<span className="break-all">{batch.filename}</span>}
        summary={`Diimport ${new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "long", year: "numeric", hour: "2-digit", minute: "2-digit", timeZone: "Asia/Jakarta" }).format(new Date(batch.created_at))} oleh ${batch.user?.name ?? "sistem"}`}
        actions={
          <>
            {batch.failed_row_count > 0 ? (
              <Button asChild variant="secondary">
                <a href={failuresHref} download>
                  <Icons.download /> Unduh Gagal Import
                </a>
              </Button>
            ) : null}
            <Button asChild variant="secondary">
              <Link href={`/orders/packing-list?import=${batch.id}`}>
                <Icons.list /> Packing List
              </Link>
            </Button>
            <Can ability="imports.create">
              <Button asChild variant="secondary">
                <Link href="/imports/create">
                  <Icons.plus /> Import Lagi
                </Link>
              </Button>
            </Can>
            <Can ability="imports.delete">
              <Button variant="danger-outline" onClick={remove} loading={action.isPending}>
                <Icons.trash /> Hapus
              </Button>
            </Can>
          </>
        }
      />

      <StatGrid>
        <StatCard label="Resi Baru" value={formatNumber(batch.order_count)} hint={batch.skipped_count ? `${formatNumber(batch.skipped_count)} resi sudah ada, dilewati` : undefined} icon={<Icons.clipboard />} tone="brand" />
        <StatCard label="Baris Barang" value={formatNumber(batch.item_count)} icon={<Icons.package />} />
        <StatCard label="SKU Belum Cocok" value={formatNumber(batch.unmatched_sku_count)} icon={<Icons.warning />} tone={batch.unmatched_sku_count ? "warning" : "neutral"} />
        <StatCard label="Gagal Diimport" value={formatNumber(batch.failed_row_count)} hint={`dari ${formatNumber(batch.row_count)} baris dibaca`} icon={<Icons.circleX />} tone={batch.failed_row_count ? "danger" : "neutral"} />
      </StatGrid>

      {batch.failed_row_count > 0 ? (
        <div className="rounded-[var(--radius-card)] border border-red-100 bg-red-50/60 p-5">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0">
              <p className="flex items-center gap-2 text-sm font-semibold text-red-800">
                <Icons.warning className="size-4" aria-hidden="true" /> {formatNumber(batch.failed_row_count)} baris gagal diimport
              </p>
              <p className="mt-1 text-xs text-red-700">Baris ini tidak masuk ke sistem. Unduh daftarnya untuk melihat nomor baris, resi, dan keterangan lengkapnya.</p>
            </div>
            <Button asChild variant="secondary">
              <a href={failuresHref} download>
                <Icons.spreadsheet /> Unduh Excel
              </a>
            </Button>
          </div>
          {batch.failure_summary?.length ? (
            <ul className="mt-4 flex flex-wrap gap-1.5">
              {batch.failure_summary.map((group) => (
                <li key={group.reason}>
                  <Badge tone="danger">
                    {group.reason} · {formatNumber(group.total)}
                  </Badge>
                </li>
              ))}
            </ul>
          ) : null}
        </div>
      ) : null}

      {batch.detected_columns?.length ? (
        <Card className="p-5">
          <p className="text-xs text-stone-400">Kolom yang terdeteksi</p>
          <div className="mt-3 flex flex-wrap gap-1.5">
            {batch.detected_columns.map((column) => (
              <Badge key={column}>
                <Icons.check className="size-3" aria-hidden="true" /> {title(column)}
              </Badge>
            ))}
          </div>
        </Card>
      ) : null}

      <Card className="overflow-hidden">
        <CardHeader title="Resi pada Berkas Ini" />
        {orders.length === 0 ? (
          <EmptyState icon={Icons.clipboard} title="Tidak ada resi" description="Berkas ini tidak menghasilkan data resi apa pun." />
        ) : (
          <ul className="divide-y divide-line" aria-label="Resi pada berkas ini">
            {orders.map((order) => (
              <ShipmentOrderCard key={order.id} order={order} />
            ))}
          </ul>
        )}
        <Pagination meta={data.orders.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="resi" />
      </Card>
    </div>
  );
}
