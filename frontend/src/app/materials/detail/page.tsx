"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { ActionButton, PageShell, SourceLink, formatQty } from "@/components/manufacturing/kit";
import type { MaterialMovementRow, MaterialShow } from "@/components/manufacturing/types";
import { WarehouseFilter, hasManyWarehouses } from "@/components/domain/warehouse";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatRupiah } from "@/lib/format";

export default function MaterialDetailPage() {
  const { id, update, query, get } = useQueryState();
  return (
    <PageShell<MaterialShow>
      path={id ? `/admin/materials/${id}` : null}
      query={query}
      back="/materials"
      backLabel="Bahan Baku"
      title={(d) => d?.material.name ?? "Memuat…"}
      summary={(d) => `${d.material.code}${d.material.category ? ` · ${d.material.category}` : ""} · satuan ${d.material.unit}`}
      actions={(d) => (
        <>
          <Can ability="material-adjustments.create">
            <Button asChild size="sm" variant="secondary">
              <Link href={`/material-adjustments/create?material=${d.material.id}`}>
                <Icons.sliders /> Sesuaikan Stok
              </Link>
            </Button>
          </Can>
          <Can ability="materials.update">
            <Button asChild size="sm" variant="secondary">
              <Link href={`/materials/detail/edit?id=${d.material.id}`}>
                <Icons.pencil /> Ubah
              </Link>
            </Button>
          </Can>
          <ActionButton ability="materials.delete" method="DELETE" path={`/admin/materials/${d.material.id}`} label="Hapus" icon={<Icons.trash />} danger confirm={{ title: "Hapus bahan ini?", description: "Hanya bahan tanpa riwayat stok, resep, atau PO yang bisa dihapus." }} />
        </>
      )}
    >
      {(d) => (
        <div className="space-y-5">
          <StatGrid>
            <StatCard label="Saldo" value={formatQty(d.material.stock, d.material.unit)} tone={d.material.is_low ? "warning" : "neutral"} hint={d.material.min_stock ? `Minimum ${formatQty(d.material.min_stock, d.material.unit)}` : undefined} />
            {d.material.cost !== undefined ? <StatCard label="Harga rata-rata" value={formatRupiah(d.material.cost)} hint={`per ${d.material.unit}`} /> : null}
            {d.material.total_cost !== undefined ? <StatCard label="Nilai stok" value={formatRupiah(d.material.total_cost)} /> : null}
            <StatCard label="Status" value={d.material.is_active ? <Badge tone="success">Aktif</Badge> : <Badge>Nonaktif</Badge>} />
          </StatGrid>
          {hasManyWarehouses(d.warehouses) || d.stocks.length > 1 ? (
            <Card className="overflow-hidden">
              <CardHeader title="Saldo per Gudang" />
              <div className="divide-y divide-line text-sm">
                {d.stocks.map((row) => (
                  <div key={row.warehouse_id} className="flex items-center justify-between px-4 py-2.5 sm:px-5">
                    <span>{row.name}</span>
                    <span className="tabular font-medium">{formatQty(row.stock, d.material.unit)}</span>
                  </div>
                ))}
              </div>
            </Card>
          ) : null}
          <Card className="overflow-hidden">
            <CardHeader
              title="Kartu Stok Bahan"
              description="Setiap perubahan saldo, terbaru di atas."
              action={<WarehouseFilter warehouses={d.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />}
            />
            <DataTable<MaterialMovementRow>
              rows={d.movements.data}
              rowKey={(m) => m.id}
              caption="Kartu stok bahan"
              columns={[
                { key: "date", header: "Tanggal", cell: (m) => formatDate(m.date), primary: true },
                { key: "source", header: "Dokumen", cell: (m) => <SourceLink url={m.source_url} label={m.source_label} /> },
                ...(hasManyWarehouses(d.warehouses) ? [{ key: "warehouse", header: "Gudang", cell: (m: MaterialMovementRow) => m.warehouse?.name ?? "-" }] : []),
                { key: "description", header: "Keterangan", cell: (m) => <span className="text-stone-600">{m.description}</span>, hideOnMobile: true },
                { key: "qty", header: "Masuk/Keluar", align: "right", cell: (m) => <span className={m.type === "in" ? "tabular text-emerald-700" : "tabular text-red-600"}>{m.type === "in" ? "+" : "−"}{formatQty(m.quantity)}</span> },
                { key: "value", header: "Nilai", align: "right", cell: (m) => (m.total_cost !== undefined ? formatRupiah(m.total_cost) : "-"), hideOnMobile: true },
                {
                  key: "balance",
                  header: get("warehouse") ? "Saldo gudang" : "Saldo",
                  align: "right",
                  cell: (m) => <span className="tabular font-medium">{formatQty(get("warehouse") ? m.warehouse_balance_after : m.balance_after)}</span>,
                },
              ]}
              empty={<p className="p-6 text-center text-sm text-stone-500">Belum ada mutasi. Isi stok awal lewat Sesuaikan Stok.</p>}
            />
            <Pagination meta={d.movements.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="mutasi" />
          </Card>
        </div>
      )}
    </PageShell>
  );
}
