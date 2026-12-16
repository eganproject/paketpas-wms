"use client";

import { PageShell } from "@/components/manufacturing/kit";
import { PurchaseOrderForm, type PurchaseOrderFormData } from "@/components/manufacturing/purchase-order-form";
import { useQueryState } from "@/hooks/use-query-state";

export default function PurchaseOrderEditPage() {
  const { id } = useQueryState();
  return (
    <PageShell<PurchaseOrderFormData> path={id ? `/admin/purchase-orders/${id}/edit` : null} back={`/purchase-orders/detail?id=${id}`} backLabel="Detail PO" title={(d) => (d?.order ? `Ubah ${d.order.code}` : "Ubah PO")}>
      {(data) => <PurchaseOrderForm data={data} />}
    </PageShell>
  );
}
