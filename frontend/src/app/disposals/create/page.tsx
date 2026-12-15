"use client";

import { BackLink, useDocumentPage } from "@/components/adjustments/shared";
import { DisposalForm, type DisposalFormData } from "@/components/disposals/disposal-form";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function CreateDisposalPage() {
  const { get } = useQueryState();
  const bucket = get("bucket");
  const product = get("product");
  const query = { ...(bucket ? { bucket } : {}), ...(product ? { product } : {}) };
  const { data, error, refetch } = useDocumentPage<DisposalFormData>("/admin/disposals/create", query, { refetchOnWindowFocus: false });
  const fromGood = (data?.bucket ?? bucket) === "good";

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/disposals" label="Barang Rusak" />}
        title={fromGood ? "Keluarkan Barang Layak Jual" : "Tangani Barang Rusak"}
        summary={data ? `Nomor dokumen ${data.code} · diambil dari stok ${fromGood ? "layak jual" : "rusak"}` : undefined}
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <DisposalForm key={`${data.bucket}-${data.preselected?.id ?? ""}`} data={data} /> : <PageSkeleton />}
    </div>
  );
}
