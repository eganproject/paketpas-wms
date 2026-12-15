"use client";

import { BackLink, StatusBadge, useDocumentPage } from "@/components/adjustments/shared";
import { Icons } from "@/components/icons";
import { ReturnForm, type ReturnFormData } from "@/components/returns/return-form";
import { Badge } from "@/components/ui/badge";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function EditReturnPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useDocumentPage<ReturnFormData>(id ? `/admin/returns/${id}/edit` : null);

  if (!id) return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penerimaan retur." />;

  const doc = data?.return;
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href={`/returns/detail?id=${id}`} label={data?.code ?? "Detail retur"} />}
        title={<span className="font-mono">{data?.code ?? "Ubah Penerimaan Retur"}</span>}
        summary="Perbarui dokumen retur yang masih berstatus draft."
        actions={
          doc ? (
            <span className="flex flex-wrap items-center gap-2">
              <StatusBadge doc={doc} />
              {doc.requires_resi_scan ? (
                <Badge tone="warning">
                  <Icons.warning className="size-3" aria-hidden="true" /> Mengubah dokumen mereset verifikasi resi
                </Badge>
              ) : null}
            </span>
          ) : null
        }
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <ReturnForm key={doc?.id} data={data} /> : <PageSkeleton />}
    </div>
  );
}
