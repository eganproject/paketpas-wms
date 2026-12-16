"use client";

import { PageShell } from "@/components/manufacturing/kit";
import { ProductionForm } from "@/components/manufacturing/production-form";
import type { ProductionFormData } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";

export default function ProductionEditPage() {
  const { id } = useQueryState();
  return (
    <PageShell<ProductionFormData> path={id ? `/admin/production-orders/${id}/edit` : null} back={`/production-orders/detail?id=${id}`} backLabel="Detail Produksi" title={(d) => (d ? `Ubah ${d.code}` : "Ubah Rencana")}>
      {(data) => <ProductionForm data={data} />}
    </PageShell>
  );
}
