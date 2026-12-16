"use client";

import { Badge } from "@/components/ui/badge";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { Select } from "@/components/ui/input";
import { WarehouseFilter } from "@/components/domain/warehouse";
import { ListPage, formatQty } from "@/components/manufacturing/kit";
import type { MaterialRow, MaterialsIndex } from "@/components/manufacturing/types";
import { formatNumber, formatRupiah } from "@/lib/format";

export default function MaterialsPage() {
  return (
    <ListPage<MaterialRow, MaterialsIndex>
      title="Bahan Baku"
      summary="Stok bahan (kain, benang, kancing, cairan) dengan satuannya sendiri. Jumlah boleh desimal."
      path="/admin/materials"
      rows={(data) => data.materials}
      createHref="/materials/create"
      createAbility="materials.create"
      createLabel="Tambah Bahan"
      searchPlaceholder="Cari kode, nama, atau kategori…"
      detailHref={(row) => `/admin/materials/${row.id}`}
      emptyTitle="Belum ada bahan baku"
      emptyDescription="Tambahkan bahan, lalu isi stok awalnya lewat Penyesuaian Bahan."
      chips={[
        { value: "active", label: "Aktif" },
        { value: "low", label: "Menipis" },
        { value: "inactive", label: "Nonaktif" },
      ]}
      extraFilters={({ get, update }, data) => (
        <>
          <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
          {data?.categories.length ? (
            <Select className="w-44" value={get("category")} onChange={(e) => update({ category: e.target.value })} placeholder="Semua kategori" options={data.categories.map((c) => ({ value: c, label: c }))} aria-label="Kategori" />
          ) : null}
        </>
      )}
      stats={(data) => (
        <StatGrid className="lg:grid-cols-3">
          <StatCard label="Jenis bahan" value={formatNumber(data.summary.count)} />
          {data.summary.stock_value !== undefined ? <StatCard label="Nilai stok bahan" value={formatRupiah(data.summary.stock_value)} hint="Saldo × harga rata-rata" /> : null}
          <StatCard label="Menipis" value={formatNumber(data.summary.low)} tone={data.summary.low ? "warning" : "neutral"} hint="Saldo ≤ stok minimum" />
        </StatGrid>
      )}
      columns={[
        {
          key: "name",
          header: "Bahan",
          sortKey: "name",
          primary: true,
          cell: (m) => (
            <div className="min-w-0">
              <p className="font-mono text-[11px] text-stone-400">{m.code}</p>
              <p className="truncate font-medium text-ink">{m.name}</p>
            </div>
          ),
        },
        { key: "category", header: "Kategori", sortKey: "category", cell: (m) => m.category ?? "-", hideOnMobile: true },
        {
          key: "stock",
          header: "Saldo",
          sortKey: "stock",
          align: "right",
          cell: (m) => (
            <span className="inline-flex items-center gap-2">
              {m.is_low ? <Badge tone="warning">Menipis</Badge> : null}
              <span className="text-right">
                <span className="tabular block font-medium">{formatQty(m.warehouse_stock ?? m.stock, m.unit)}</span>
                {m.warehouse_stock !== undefined ? <span className="block text-xs text-stone-500">total {formatQty(m.stock)}</span> : null}
              </span>
            </span>
          ),
        },
        { key: "cost", header: "Harga rata-rata", sortKey: "cost", align: "right", cell: (m) => (m.cost !== undefined ? `${formatRupiah(m.cost)}/${m.unit}` : "-"), hideOnMobile: true },
        { key: "value", header: "Nilai", align: "right", cell: (m) => (m.total_cost !== undefined ? formatRupiah(m.total_cost) : "-") },
        { key: "status", header: "Status", cell: (m) => (m.is_active ? <Badge tone="success">Aktif</Badge> : <Badge>Nonaktif</Badge>), hideOnMobile: true },
      ]}
    />
  );
}
