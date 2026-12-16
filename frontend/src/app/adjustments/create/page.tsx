"use client";

import { AdjustmentForm, type AdjustmentFormData } from "@/components/adjustments/adjustment-form";
import { BackLink, useDocumentPage } from "@/components/adjustments/shared";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";

export default function CreateAdjustmentPage() {
  const { data, error, refetch } = useDocumentPage<AdjustmentFormData>("/admin/adjustments/create");

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/adjustments" label="Penyesuaian Stok" />}
        title="Buat Penyesuaian Stok"
        summary="Masukkan hasil hitung fisik; selisih terhadap saldo tercatat dihitung otomatis."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <AdjustmentForm data={data} /> : <PageSkeleton />}
    </div>
  );
}
