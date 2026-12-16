"use client";

import { Card, CardHeader, DescriptionList, CardBody } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { PageShell, formatQty } from "@/components/manufacturing/kit";
import type { MaterialAdjustmentRow, MaterialMovementRow } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatDateTime, formatRupiah } from "@/lib/format";

interface Data {
  adjustment: MaterialAdjustmentRow & { created_at: string };
  movements: MaterialMovementRow[];
}

export default function MaterialAdjustmentDetailPage() {
  const { id } = useQueryState();
  return (
    <PageShell<Data> path={id ? `/admin/material-adjustments/${id}` : null} back="/material-adjustments" backLabel="Penyesuaian Bahan" title={(d) => <span className="font-mono">{d?.adjustment.code ?? "Memuat…"}</span>} summary={(d) => `${d.adjustment.reason_label} · ${formatDate(d.adjustment.date)}`}>
      {(d) => (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <Card className="overflow-hidden lg:col-span-2">
            <CardHeader title="Mutasi Bahan" />
            <DataTable<MaterialMovementRow>
              rows={d.movements}
              rowKey={(m) => m.id}
              caption="Mutasi bahan"
              columns={[
                { key: "material", header: "Bahan", primary: true, cell: (m) => <span>{m.material?.code} · {m.material?.name}</span> },
                ...(d.adjustment.to_warehouse ? [{ key: "warehouse", header: "Gudang", cell: (m: MaterialMovementRow) => m.warehouse?.name ?? "-" }] : []),
                { key: "qty", header: "Jumlah", align: "right", cell: (m) => <span className={m.type === "in" ? "text-emerald-700" : "text-red-600"}>{m.type === "in" ? "+" : "−"}{formatQty(m.quantity, m.material?.unit)}</span> },
                { key: "cost", header: "Nilai", align: "right", cell: (m) => (m.total_cost !== undefined ? formatRupiah(m.total_cost) : "-") },
                { key: "balance", header: "Saldo sesudah", align: "right", cell: (m) => formatQty(m.balance_after, m.material?.unit) },
              ]}
            />
          </Card>
          <Card>
            <CardHeader title="Keterangan" />
            <CardBody>
              <DescriptionList
                items={[
                  { label: "Alasan", value: d.adjustment.reason_label },
                  ...(d.adjustment.to_warehouse
                    ? [
                        { label: "Dari gudang", value: d.adjustment.warehouse?.name ?? "-" },
                        { label: "Ke gudang", value: d.adjustment.to_warehouse.name },
                      ]
                    : d.adjustment.warehouse
                      ? [{ label: "Gudang", value: d.adjustment.warehouse.name }]
                      : []),
                  { label: "Tanggal", value: formatDate(d.adjustment.date) },
                  { label: "Catatan", value: d.adjustment.note ?? "-" },
                  { label: "Dibuat oleh", value: d.adjustment.user?.name ?? "-" },
                  { label: "Dibuat", value: formatDateTime(d.adjustment.created_at) },
                ]}
              />
            </CardBody>
          </Card>
        </div>
      )}
    </PageShell>
  );
}
