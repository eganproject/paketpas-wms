"use client";

import { MaterialForm } from "@/components/manufacturing/material-form";
import { PageShell } from "@/components/manufacturing/kit";
import type { MaterialFormData } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";

export default function MaterialEditPage() {
  const { id } = useQueryState();
  return (
    <PageShell<MaterialFormData> path={id ? `/admin/materials/${id}/edit` : null} back={`/materials/detail?id=${id}`} backLabel="Detail bahan" title={(d) => (d?.material ? `Ubah ${d.material.name}` : "Ubah Bahan")}>
      {(data) => <MaterialForm data={data} />}
    </PageShell>
  );
}
