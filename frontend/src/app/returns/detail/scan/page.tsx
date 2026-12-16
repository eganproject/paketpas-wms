"use client";

import { BackLink, useDocumentPage } from "@/components/adjustments/shared";
import { ReturnScan, type ReturnScanProgress } from "@/components/returns/return-scan";
import type { ReturnReceipt } from "@/components/returns/types";
import { Badge } from "@/components/ui/badge";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

interface ReturnScanData {
  return: ReturnReceipt;
  progress: ReturnScanProgress;
}

export default function ReturnScanPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useDocumentPage<ReturnScanData>(id ? `/admin/returns/${id}/scan` : null, undefined, { refetchOnWindowFocus: false });

  if (!id) return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penerimaan retur." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;

  const doc = data.return;
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href={`/returns/detail?id=${doc.id}`} label={doc.code} />}
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span>
              Verifikasi <span className="font-mono">{doc.code}</span>
            </span>
            {doc.is_marketplace ? <Badge tone="info">{doc.marketplace}</Badge> : <Badge tone="neutral">Non-marketplace</Badge>}
          </span>
        }
        summary={`${doc.is_marketplace ? doc.marketplace : "Non-marketplace"} · ${doc.sender}`}
      />
      <ReturnScan doc={doc} progress={data.progress} onVerified={() => void refetch()} />
    </div>
  );
}
