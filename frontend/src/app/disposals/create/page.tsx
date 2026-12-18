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
  const action = get("action");
  const lot = get("lot");
  const query = { ...(bucket ? { bucket } : {}), ...(product ? { product } : {}), ...(action ? { action } : {}), ...(lot ? { lot } : {}) };
  const { data, error, refetch } = useDocumentPage<DisposalFormData>("/admin/disposals/create", query, { refetchOnWindowFocus: false });
  const fromGood = (data?.bucket ?? bucket) === "good";

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/disposals" label="Stok Karantina" />}
        title={fromGood ? "Keluarkan Barang Layak Jual" : "Tangani Barang Karantina"}
        summary={data ? `Nomor dokumen ${data.code} · diambil dari stok ${fromGood ? "layak jual" : "karantina"}` : undefined}
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <DisposalForm key={`${data.bucket}-${data.preselected?.id ?? ""}-${data.preselectedAction ?? ""}`} data={data} /> : <PageSkeleton />}
    </div>
  );
}
