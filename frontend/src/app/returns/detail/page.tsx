"use client";

import { BackLink, StatusBadge } from "@/components/adjustments/shared";
import { ReturnActions, ReturnBody, returnSubtitle, useReturn } from "@/components/returns/return-detail";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function ReturnDetailPage() {
  const { id } = useQueryState();
  const { data, error, refetch, isLoading } = useReturn(id);

  if (!id) return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penerimaan retur." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const doc = data.return;
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/returns" label="Penerimaan Retur" />}
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono">{doc.code}</span>
            <StatusBadge doc={doc} />
          </span>
        }
        summary={returnSubtitle(doc)}
        actions={<ReturnActions doc={doc} />}
      />
      <ReturnBody data={data} />
    </div>
  );
}
