"use client";

import { BomForm } from "@/components/manufacturing/bom-form";
import { PageShell } from "@/components/manufacturing/kit";
import type { BomFormData } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";

export default function BomEditPage() {
  const { id } = useQueryState();
  return (
    <PageShell<BomFormData> path={id ? `/admin/boms/${id}/edit` : null} back={`/boms/detail?id=${id}`} backLabel="Detail Resep" title={(d) => (d?.bom?.product ? `Ubah Resep ${d.bom.product.name}` : "Ubah Resep")} summary={() => "Perintah produksi yang sudah dibuat tidak ikut berubah."}>
      {(data) => <BomForm data={data} />}
    </PageShell>
  );
}
