"use client";

import { Badge } from "@/components/ui/badge";
import { Select } from "@/components/ui/input";
import { originLabel } from "@/components/manufacturing/po-share";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { WarehouseFilter, type WarehouseOption } from "@/components/domain/warehouse";
import { ListPage, StatusBadge } from "@/components/manufacturing/kit";
import type { OptionRowList, PurchaseOrderRow, SupplierRef } from "@/components/manufacturing/types";
import { formatDate, formatNumber, formatRupiah } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface Data {
  orders: Paginated<PurchaseOrderRow>;
  summary: { open: number; open_value?: number; late: number; draft: number };
  statuses: OptionRowList;
  suppliers: SupplierRef[];
  warehouses: WarehouseOption[];
}

export default function PurchaseOrdersPage() {
  return (
    <ListPage<PurchaseOrderRow, Data>
      title="Purchase Order"
      summary="Pesan bahan baku atau barang jadi ke pemasok, lalu catat penerimaan dan tagihannya."
      path="/admin/purchase-orders"
      rows={(d) => d.orders}
      createHref="/purchase-orders/create"
      createAbility="purchase-orders.create"
      createLabel="Buat PO"
      chips={[
        { value: "draft", label: "Draft" },
        { value: "ordered", label: "Dipesan" },
        { value: "partial", label: "Sebagian" },
        { value: "received", label: "Diterima" },
        { value: "closed", label: "Ditutup" },
        { value: "cancelled", label: "Batal" },
      ]}
      searchPlaceholder="Cari nomor PO, referensi, atau pemasok…"
      detailHref={(row) => `/admin/purchase-orders/${row.id}`}
      emptyTitle="Belum ada PO"
      emptyDescription="Buat PO ke pemasok untuk bahan baku atau barang jadi."
      extraFilters={({ get, update }, data) => (
        <>
          <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
          {data?.suppliers.length ? <Select className="w-48" value={get("supplier")} onChange={(e) => update({ supplier: e.target.value })} placeholder="Semua pemasok" options={data.suppliers.map((s) => ({ value: s.id, label: s.name }))} aria-label="Pemasok" /> : null}
        </>
      )}
      stats={(d) => (
        <StatGrid>
          <StatCard label="PO berjalan" value={formatNumber(d.summary.open)} hint="Dipesan atau diterima sebagian" />
          {d.summary.open_value !== undefined ? <StatCard label="Nilai PO berjalan" value={formatRupiah(d.summary.open_value)} /> : null}
          <StatCard label="Terlambat datang" value={formatNumber(d.summary.late)} tone={d.summary.late ? "danger" : "neutral"} hint="Lewat perkiraan datang" />
          <StatCard label="Draft" value={formatNumber(d.summary.draft)} />
        </StatGrid>
      )}
      columns={[
        {
          key: "code",
          header: "Nomor",
          sortKey: "code",
          primary: true,
          cell: (o) => (
            <span className="inline-flex flex-wrap items-center gap-1.5">
              <span className="font-mono text-sm">{o.code}</span>
              {originLabel(o.origin) ? <Badge tone="purple">{originLabel(o.origin)}</Badge> : null}
            </span>
          ),
        },
        { key: "supplier", header: "Pemasok", cell: (o) => o.supplier?.name ?? "-" },
        { key: "date", header: "Tanggal", sortKey: "date", cell: (o) => formatDate(o.date) },
        { key: "expected", header: "Perkiraan datang", cell: (o) => formatDate(o.expected_date), hideOnMobile: true },
        { key: "total", header: "Total", sortKey: "total", align: "right", cell: (o) => (o.total !== undefined ? formatRupiah(o.total) : "-") },
        { key: "status", header: "Status", sortKey: "status", cell: (o) => <StatusBadge status={o.status} label={o.status_label} /> },
      ]}
    />
  );
}
