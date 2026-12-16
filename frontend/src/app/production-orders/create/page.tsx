"use client";

import { PageShell } from "@/components/manufacturing/kit";
import { ProductionForm } from "@/components/manufacturing/production-form";
import type { ProductionFormData } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";

export default function ProductionCreatePage() {
  const { get } = useQueryState();
  return (
    <PageShell<ProductionFormData> path="/admin/production-orders/create" back="/production-orders" backLabel="Perintah Produksi" title={() => "Rencana Produksi Baru"} summary={() => "Bahan belum keluar sampai produksi dimulai."}>
      {(data) => <ProductionForm data={data} product={get("product") || undefined} />}
    </PageShell>
  );
}
