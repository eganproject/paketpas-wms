"use client";

import { MaterialForm } from "@/components/manufacturing/material-form";
import { PageShell } from "@/components/manufacturing/kit";
import type { MaterialFormData } from "@/components/manufacturing/types";

export default function MaterialCreatePage() {
  return (
    <PageShell<MaterialFormData> path="/admin/materials/create" back="/materials" backLabel="Bahan Baku" title={() => "Tambah Bahan"} summary={() => "Stok awal diisi sesudah bahan tersimpan, lewat Penyesuaian Bahan."}>
      {(data) => <MaterialForm data={data} />}
    </PageShell>
  );
}
