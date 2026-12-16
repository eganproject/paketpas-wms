"use client";

import { BomForm } from "@/components/manufacturing/bom-form";
import { PageShell } from "@/components/manufacturing/kit";
import type { BomFormData } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";

export default function BomCreatePage() {
  const { get } = useQueryState();
  const product = get("product");
  return (
    <PageShell<BomFormData> path="/admin/boms/create" query={product ? { product } : undefined} back="/boms" backLabel="Resep (BOM)" title={() => "Buat Resep"} summary={() => "Bahan apa saja dan berapa banyak untuk membuat satu barang jadi."}>
      {(data) => <BomForm data={data} />}
    </PageShell>
  );
}
