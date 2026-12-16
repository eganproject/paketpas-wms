"use client";

import { toOptions } from "@/components/ui/filter-bar";
import { ListPage, formatQty } from "@/components/manufacturing/kit";
import type { BomRow } from "@/components/manufacturing/types";
import { formatRupiah } from "@/lib/format";
import type { Paginated } from "@/lib/types";

export default function BomsPage() {
  return (
    <ListPage<BomRow, { boms: Paginated<BomRow>; materials?: { id: number; code: string; name: string }[] }>
      title="Resep (BOM)"
      summary="Daftar bahan untuk membuat tiap barang jadi. Dipakai untuk menghitung kebutuhan bahan dan HPP produksi."
      path="/admin/boms"
      rows={(d) => d.boms}
      createHref="/boms/create"
      createAbility="boms.update"
      createLabel="Buat Resep"
      searchPlaceholder="Cari SKU atau nama barang…"
      filters={(data) => [{ kind: "select", key: "material", label: "Memakai bahan", placeholder: "Semua bahan", options: toOptions(data?.materials, (m) => `${m.code} · ${m.name}`), primary: true }]}
      detailHref={(row) => `/admin/boms/${row.id}`}
      emptyTitle="Belum ada resep"
      emptyDescription="Buat resep agar perintah produksi bisa menghitung bahan otomatis."
      columns={[
        {
          key: "product",
          header: "Barang jadi",
          primary: true,
          cell: (b) => (
            <div>
              <p className="font-medium text-ink">{b.product?.name ?? "-"}</p>
              <p className="font-mono text-xs text-stone-500">{b.product?.sku}</p>
            </div>
          ),
        },
        { key: "output", header: "Untuk", align: "right", cell: (b) => formatQty(b.output_quantity, "pcs") },
        { key: "items", header: "Bahan", cell: (b) => (b.items ?? []).map((i) => i.material?.name).filter(Boolean).join(", ") || `${b.items_count ?? 0} bahan`, hideOnMobile: true },
        { key: "cost", header: "HPP standar/pcs", align: "right", cell: (b) => (b.standard_cost !== undefined && b.standard_cost !== null ? formatRupiah(b.standard_cost) : "-") },
      ]}
    />
  );
}
