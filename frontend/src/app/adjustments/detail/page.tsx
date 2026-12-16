"use client";

import { AdjustmentActions, AdjustmentBody, adjustmentSubtitle, useAdjustment } from "@/components/adjustments/adjustment-detail";
import { BackLink, StatusBadge } from "@/components/adjustments/shared";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function AdjustmentDetailPage() {
  const { id } = useQueryState();
  const { data, error, refetch, isLoading } = useAdjustment(id);

  if (!id) return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penyesuaian stok." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const adjustment = data.adjustment;
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/adjustments" label="Penyesuaian Stok" />}
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono">{adjustment.code}</span>
            <StatusBadge doc={adjustment} />
          </span>
        }
        summary={adjustmentSubtitle(adjustment)}
        actions={<AdjustmentActions adjustment={adjustment} />}
      />
      <AdjustmentBody adjustment={adjustment} />
    </div>
  );
}
