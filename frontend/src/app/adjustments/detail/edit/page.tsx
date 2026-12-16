"use client";

import { AdjustmentForm, type AdjustmentFormData } from "@/components/adjustments/adjustment-form";
import { BackLink, StatusBadge, useDocumentPage } from "@/components/adjustments/shared";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function EditAdjustmentPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useDocumentPage<AdjustmentFormData>(id ? `/admin/adjustments/${id}/edit` : null);

  if (!id) return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penyesuaian stok." />;

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href={`/adjustments/detail?id=${id}`} label={data?.code ?? "Detail penyesuaian"} />}
        title={<span className="font-mono">{data?.code ?? "Ubah Penyesuaian Stok"}</span>}
        summary="Perbarui hasil hitung selama dokumen belum disetujui."
        actions={data?.adjustment ? <StatusBadge doc={data.adjustment} /> : null}
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <AdjustmentForm key={data.adjustment?.id} data={data} /> : <PageSkeleton />}
    </div>
  );
}
