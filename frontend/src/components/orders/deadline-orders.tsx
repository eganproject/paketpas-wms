"use client";

import Link from "next/link";
import { Badge } from "@/components/ui/badge";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState } from "@/components/ui/feedback";
import { Icons } from "@/components/icons";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import { dateTimeLong, dayMonthTime, deadlineStatus, poDaysLabel, relativeDeadline, timeOnly } from "./deadline-utils";
import type { ShipmentOrderRow } from "./types";
import { useSort } from "./use-sort";

/**
 * Daftar resi Tenggat PO (halaman utama dan rincian satu tanggal). Urutan
 * bawaan: prioritas lalu batas kirim terdekat (sort=batas, asc).
 */
export function DeadlineOrdersTable({
  orders,
  now,
  variant,
  loading,
  emptyText,
}: {
  orders: ShipmentOrderRow[];
  now: string;
  variant: "index" | "day";
  loading?: boolean;
  emptyText: string;
}) {
  const { sort, onSortChange } = useSort(["batas", "asc"]);
  const isLate = (order: ShipmentOrderRow) => !!order.ship_by && new Date(order.ship_by).getTime() < new Date(now).getTime();

  const columns: Column<ShipmentOrderRow>[] = [
    {
      key: "resi",
      header: "No. Resi",
      sortKey: "resi",
      primary: true,
      cell: (order) => (
        <div className="min-w-0">
          <span className="inline-flex flex-wrap items-center gap-1">
            <Link
              href={`/orders?search=${encodeURIComponent(order.tracking_number)}&search_by=tracking_number&range=semua`}
              className="font-mono text-[13px] font-medium text-ink hover:underline"
            >
              {order.tracking_number}
            </Link>
            {order.is_priority ? <Badge tone="danger">Prioritas</Badge> : null}
          </span>
          <p className="text-[11px] text-stone-400">
            {[order.order_number, order.store_name, variant === "day" ? order.courier : null].filter(Boolean).join(" · ")}
          </p>
        </div>
      ),
    },
    {
      key: "items",
      header: "Barang",
      cell: (order) => {
        const items = order.items ?? [];
        if (variant === "day") {
          return (
            <div className="max-w-xs text-sm">
              {items.map((item) => (
                <p key={item.id} className="truncate">
                  {item.sku} <span className="text-stone-500">× {formatNumber(item.quantity)}</span>
                </p>
              ))}
            </div>
          );
        }
        const first = items[0];
        return (
          <div className="max-w-xs">
            {first ? (
              <p className="truncate text-sm" title={items.map((item) => `${item.sku} × ${item.quantity}`).join(", ")}>
                {first.sku} × {formatNumber(first.quantity)}
                {items.length > 1 ? <span className="text-xs text-stone-500"> +{items.length - 1} SKU</span> : null}
              </p>
            ) : null}
            {order.courier ? <p className="truncate text-[11px] text-stone-400">{order.courier}</p> : null}
          </div>
        );
      },
    },
    { key: "lama", header: "Lama PO", sortKey: "lama", cell: (order) => <span className="whitespace-nowrap text-sm">{poDaysLabel(order.po_days)}</span> },
    {
      key: "dibayar",
      header: "Dibayar",
      sortKey: "dibayar",
      cell: (order) => <span className="whitespace-nowrap text-sm text-stone-600">{dayMonthTime(order.paid_at ?? order.order_date)}</span>,
    },
    {
      key: "batas",
      header: variant === "day" ? "Jam batas" : "Batas kirim",
      sortKey: "batas",
      cell: (order) =>
        order.ship_by ? (
          <div className="whitespace-nowrap">
            <p className={cn("text-sm font-medium", isLate(order) ? "text-rose-700" : "text-ink")}>{variant === "day" ? timeOnly(order.ship_by) : dateTimeLong(order.ship_by)}</p>
            <p className={cn("text-[11px]", isLate(order) ? "text-rose-700" : "text-stone-500")}>{relativeDeadline(order.ship_by, now)}</p>
          </div>
        ) : (
          <span className="text-sm text-stone-500">Belum ada</span>
        ),
    },
    {
      key: "status",
      header: "Status",
      cell: (order) => {
        const status = deadlineStatus(order.stock_status);
        return (
          <div>
            <Badge tone={status.tone}>{status.label}</Badge>
            {order.stock_note ? (
              <p className="mt-0.5 max-w-48 truncate text-[11px] text-stone-500" title={order.stock_note}>
                {order.stock_note}
              </p>
            ) : null}
          </div>
        );
      },
    },
  ];

  return (
    <DataTable
      rows={orders}
      columns={columns}
      rowKey={(order) => order.id}
      loading={loading}
      sort={sort}
      onSortChange={onSortChange}
      caption="Daftar resi"
      empty={<EmptyState icon={Icons.clipboard} title={emptyText} />}
    />
  );
}
