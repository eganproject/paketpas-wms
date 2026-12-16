"use client";

import { WarehouseFilter, type WarehouseOption } from "@/components/domain/warehouse";
import { ListPage } from "@/components/manufacturing/kit";
import type { MaterialAdjustmentRow, OptionRowList } from "@/components/manufacturing/types";
import { formatDate, formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface Data {
  adjustments: Paginated<MaterialAdjustmentRow>;
  reasons: OptionRowList;
  warehouses: WarehouseOption[];
}

export default function MaterialAdjustmentsPage() {
  return (
    <ListPage<MaterialAdjustmentRow, Data>
      title="Penyesuaian Bahan"
      summary="Stok awal, hasil hitung ulang, bahan rusak, hilang, atau terpakai di luar produksi. Langsung berlaku saat disimpan."
      path="/admin/material-adjustments"
      rows={(d) => d.adjustments}
      createHref="/material-adjustments/create"
      createAbility="material-adjustments.create"
      createLabel="Buat Penyesuaian"
      chipKey="reason"
      chips={[
        { value: "opening", label: "Stok awal" },
        { value: "count", label: "Opname" },
        { value: "damaged", label: "Rusak" },
        { value: "lost", label: "Hilang" },
        { value: "usage", label: "Pemakaian lain" },
        { value: "transfer", label: "Pindah gudang" },
      ]}
      extraFilters={({ get, update }, data) => <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />}
      searchPlaceholder="Cari nomor atau catatan…"
      detailHref={(row) => `/admin/material-adjustments/${row.id}`}
      emptyTitle="Belum ada penyesuaian bahan"
      emptyDescription="Mulai dengan mencatat stok awal bahan."
      columns={[
        { key: "code", header: "Nomor", primary: true, cell: (a) => <span className="font-mono text-sm">{a.code}</span> },
        { key: "date", header: "Tanggal", cell: (a) => formatDate(a.date) },
        { key: "reason", header: "Alasan", cell: (a) => a.reason_label },
        {
          key: "warehouse",
          header: "Gudang",
          cell: (a) => (a.to_warehouse ? `${a.warehouse?.name ?? "-"} → ${a.to_warehouse.name}` : (a.warehouse?.name ?? "-")),
          hideOnMobile: true,
        },
        { key: "items", header: "Baris", align: "right", cell: (a) => formatNumber(a.items_count) },
        { key: "user", header: "Oleh", cell: (a) => a.user?.name ?? "-", hideOnMobile: true },
      ]}
    />
  );
}
