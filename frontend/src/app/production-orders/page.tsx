"use client";

import { Badge } from "@/components/ui/badge";
import { DateRangePicker } from "@/components/ui/date-picker";
import { originLabel } from "@/components/manufacturing/po-share";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { WarehouseFilter, type WarehouseOption } from "@/components/domain/warehouse";
import { ListPage, StatusBadge, formatQty } from "@/components/manufacturing/kit";
import type { ProductionOrderRow } from "@/components/manufacturing/types";
import { formatDate, formatNumber, formatRupiah } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface Data {
  orders: Paginated<ProductionOrderRow>;
  summary: { draft: number; in_progress: number; wip_value?: number; completed_month: number };
  warehouses: WarehouseOption[];
}

export default function ProductionOrdersPage() {
  return (
    <ListPage<ProductionOrderRow, Data>
      title="Perintah Produksi"
      summary="Rencana produksi, bahan yang sedang diproses (WIP), sampai hasil masuk stok."
      path="/admin/production-orders"
      rows={(d) => d.orders}
      createHref="/production-orders/create"
      createAbility="production-orders.create"
      createLabel="Rencana Produksi"
      chips={[
        { value: "draft", label: "Rencana" },
        { value: "in_progress", label: "Sedang Diproduksi" },
        { value: "completed", label: "Selesai" },
        { value: "cancelled", label: "Dibatalkan" },
      ]}
      searchPlaceholder="Cari nomor, catatan, atau barang…"
      detailHref={(row) => `/admin/production-orders/${row.id}`}
      emptyTitle="Belum ada produksi"
      emptyDescription="Buat rencana produksi dari resep barang jadi."
      extraFilters={({ get, update }, data) => (
        <>
          <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
          <DateRangePicker from={get("from")} to={get("to")} all={!get("from") && !get("to")} onChange={(next) => update({ from: next.from ?? "", to: next.to ?? "" })} />
        </>
      )}
      stats={(d) => (
        <StatGrid>
          <StatCard label="Rencana" value={formatNumber(d.summary.draft)} />
          <StatCard label="Sedang diproduksi" value={formatNumber(d.summary.in_progress)} tone={d.summary.in_progress ? "brand" : "neutral"} />
          {d.summary.wip_value !== undefined ? <StatCard label="Nilai WIP" value={formatRupiah(d.summary.wip_value)} hint="Bahan yang sedang di produksi" /> : null}
          <StatCard label="Selesai bulan ini" value={formatNumber(d.summary.completed_month)} tone="success" />
        </StatGrid>
      )}
      columns={[
        {
          key: "code",
          header: "Nomor",
          primary: true,
          cell: (o) => (
            <span className="inline-flex flex-wrap items-center gap-1.5">
              <span className="font-mono text-sm">{o.code}</span>
              {originLabel(o.origin) ? <Badge tone="purple">{originLabel(o.origin)}</Badge> : null}
            </span>
          ),
        },
        { key: "outputs", header: "Barang", cell: (o) => (o.outputs ?? []).map((out) => `${out.product?.name ?? "-"} × ${formatQty(out.planned_quantity)}`).join(", ") },
        { key: "date", header: "Tanggal", cell: (o) => formatDate(o.date), hideOnMobile: true },
        { key: "target", header: "Target", cell: (o) => <span className={o.is_late ? "font-medium text-red-600" : undefined}>{formatDate(o.target_date)}</span>, hideOnMobile: true },
        { key: "status", header: "Status", cell: (o) => <StatusBadge status={o.status} label={o.status_label} /> },
      ]}
    />
  );
}
