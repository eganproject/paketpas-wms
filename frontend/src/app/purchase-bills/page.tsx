"use client";

import { toOptions } from "@/components/ui/filter-bar";

import { StatCard, StatGrid } from "@/components/ui/stat";
import { ListPage, StatusBadge } from "@/components/manufacturing/kit";
import type { OptionRowList, PurchaseBillRow, SupplierRef } from "@/components/manufacturing/types";
import { formatDate, formatNumber, formatRupiah } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface Data {
  bills: Paginated<PurchaseBillRow>;
  summary: { outstanding?: number; overdue?: number; due_week?: number; open: number };
  statuses: OptionRowList;
  suppliers: SupplierRef[];
}

export default function PurchaseBillsPage() {
  return (
    <ListPage<PurchaseBillRow, Data>
      title="Tagihan Pemasok"
      summary="Utang ke pemasok dari PO yang barangnya sudah diterima. Catat pembayaran sampai lunas."
      path="/admin/purchase-bills"
      rows={(d) => d.bills}
      chips={[
        { value: "open", label: "Belum lunas" },
        { value: "overdue", label: "Lewat jatuh tempo" },
        { value: "paid", label: "Lunas" },
        { value: "cancelled", label: "Batal" },
      ]}
      searchPlaceholder="Cari nomor tagihan, faktur, atau pemasok…"
      detailHref={(row) => `/admin/purchase-bills/${row.id}`}
      emptyTitle="Belum ada tagihan"
      emptyDescription="Tagihan dicatat dari halaman PO setelah barang diterima."
      filters={(data) => [
        { kind: "date", label: "Tanggal tagihan", primary: true },
        { kind: "select", key: "supplier", label: "Pemasok", options: toOptions(data?.suppliers), primary: true },
        { kind: "date", label: "Jatuh tempo", from: "due_from", to: "due_to", range: "due_range" },
      ]}
      stats={(d) => (
        <StatGrid>
          <StatCard label="Tagihan belum lunas" value={formatNumber(d.summary.open)} />
          {d.summary.outstanding !== undefined ? <StatCard label="Sisa utang" value={formatRupiah(d.summary.outstanding)} /> : null}
          {d.summary.overdue !== undefined ? <StatCard label="Lewat jatuh tempo" value={formatRupiah(d.summary.overdue)} tone={d.summary.overdue ? "danger" : "neutral"} /> : null}
          {d.summary.due_week !== undefined ? <StatCard label="Jatuh tempo 7 hari" value={formatRupiah(d.summary.due_week)} tone={d.summary.due_week ? "warning" : "neutral"} /> : null}
        </StatGrid>
      )}
      columns={[
        { key: "code", header: "Nomor", sortKey: "code", primary: true, cell: (b) => <span className="font-mono text-sm">{b.code}</span> },
        { key: "supplier", header: "Pemasok", cell: (b) => b.supplier?.name ?? "-" },
        { key: "invoice", header: "Faktur", cell: (b) => b.invoice_number ?? "-", hideOnMobile: true },
        { key: "date", header: "Tanggal", sortKey: "date", cell: (b) => formatDate(b.date), hideOnMobile: true },
        { key: "due", header: "Jatuh tempo", sortKey: "due_date", cell: (b) => <span className={b.is_overdue ? "font-medium text-red-600" : undefined}>{formatDate(b.due_date)}</span> },
        { key: "total", header: "Total", sortKey: "total", align: "right", cell: (b) => (b.total !== undefined ? formatRupiah(b.total) : "-") },
        { key: "outstanding", header: "Sisa", align: "right", cell: (b) => (b.outstanding !== undefined ? formatRupiah(b.outstanding) : "-") },
        { key: "status", header: "Status", cell: (b) => <StatusBadge status={b.status} label={b.status_label} /> },
      ]}
    />
  );
}
