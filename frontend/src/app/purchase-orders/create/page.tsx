"use client";

import { PageShell } from "@/components/manufacturing/kit";
import { PurchaseOrderForm, type PurchaseOrderFormData } from "@/components/manufacturing/purchase-order-form";

export default function PurchaseOrderCreatePage() {
  return (
    <PageShell<PurchaseOrderFormData> path="/admin/purchase-orders/create" back="/purchase-orders" backLabel="Purchase Order" title={() => "Buat PO"} summary={() => "Simpan sebagai draft dulu, atau langsung pesan ke pemasok."}>
      {(data) => <PurchaseOrderForm data={data} />}
    </PageShell>
  );
}
