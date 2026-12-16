"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { useRedirectingPage } from "@/components/inbounds/use-redirecting-page";
import { OutboundForm } from "@/components/outbounds/outbound-form";
import type { OutboundFormData } from "@/components/outbounds/types";
import { Badge } from "@/components/ui/badge";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function OutboundEditPage() {
  const { id } = useQueryState();
  // Dokumen yang tidak bisa diubah dijawab Laravel dengan redirect ke detail.
  const { data, error, refetch } = useRedirectingPage<OutboundFormData>(id ? `/admin/outbounds/${id}/edit` : null);

  if (!id) {
    return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penjualan manual atau pesanan." />;
  }

  const marketplace = data?.outbound?.is_marketplace;
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href={`/outbounds/detail?id=${id}`} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> {data?.code ?? "Detail dokumen"}
          </Link>
        }
        title={<span className="font-mono">{data?.code ?? (marketplace ? "Ubah Pengiriman Pesanan" : "Ubah Penjualan Manual")}</span>}
        summary="Perbarui dokumen pengiriman yang masih berstatus draft."
        actions={
          marketplace ? (
            <Badge tone="warning">
              <Icons.warning className="size-3.5" aria-hidden="true" /> Baris yang diubah perlu discan ulang
            </Badge>
          ) : null
        }
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data?.outbound ? <OutboundForm key={data.outbound.id} data={data} /> : <PageSkeleton />}
    </div>
  );
}
