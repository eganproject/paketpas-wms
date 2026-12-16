"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { InboundForm } from "@/components/inbounds/inbound-form";
import { useRedirectingPage } from "@/components/inbounds/use-redirecting-page";
import type { InboundFormData } from "@/components/inbounds/types";
import { Badge } from "@/components/ui/badge";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function InboundEditPage() {
  const { id } = useQueryState();
  // Dokumen yang tidak bisa diubah dijawab Laravel dengan redirect ke detail.
  const { data, error, refetch } = useRedirectingPage<InboundFormData>(id ? `/admin/inbounds/${id}/edit` : null);

  if (!id) {
    return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penerimaan barang." />;
  }

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href={`/inbounds/detail?id=${id}`} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> {data?.code ?? "Detail dokumen"}
          </Link>
        }
        title={
          <span className="inline-flex flex-wrap items-center gap-2">
            <span className="font-mono">{data?.code ?? "Ubah Penerimaan Barang"}</span> <Badge tone="neutral">Draft</Badge>
          </span>
        }
        summary="Perbarui dokumen penerimaan barang yang masih berstatus draft."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data?.inbound ? <InboundForm key={data.inbound.id} data={data} /> : <PageSkeleton />}
    </div>
  );
}
