"use client";

import { BackLink, useDocumentPage } from "@/components/adjustments/shared";
import { ReturnForm, type ReturnFormData } from "@/components/returns/return-form";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function CreateReturnPage() {
  const { get } = useQueryState();
  const type = get("type");
  const { data, error, refetch } = useDocumentPage<ReturnFormData>("/admin/returns/create", type ? { type } : {});

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/returns" label="Penerimaan Retur" />}
        title="Buat Penerimaan Retur"
        summary="Catat barang yang dikembalikan pembeli dari marketplace maupun pengiriman biasa."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <ReturnForm key={data.defaultType} data={data} /> : <PageSkeleton />}
    </div>
  );
}
