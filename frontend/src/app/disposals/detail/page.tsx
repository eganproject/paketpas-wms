"use client";

import { BackLink, StatusBadge } from "@/components/adjustments/shared";
import { DisposalActions, DisposalBody, disposalSubtitle, useDisposal } from "@/components/disposals/disposal-detail";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function DisposalDetailPage() {
  const { id } = useQueryState();
  const { data, error, refetch, isLoading } = useDisposal(id);

  if (!id) return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari halaman barang rusak." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const doc = data.disposal;
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/disposals?tab=riwayat" label="Stok Karantina" />}
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono">{doc.code}</span>
            <StatusBadge doc={doc} />
          </span>
        }
        summary={disposalSubtitle(doc)}
        actions={<DisposalActions doc={doc} />}
      />
      <DisposalBody data={data} />
    </div>
  );
}
