"use client";

import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { MarketplaceMark } from "@/components/orders/marketplace-mark";
import type { ShipmentOrderRow } from "@/components/orders/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { useAdminAction } from "@/hooks/use-admin-action";
import { formatDateTime, formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

/**
 * Satu resi hasil import (daftar Data Resi dan isi satu berkas): baris judul
 * lalu barang, pengiriman, dan jumlah. `rematchFilters` diisi bila tombol
 * Cocokkan Ulang per resi ditampilkan.
 */
export function ShipmentOrderCard({ order, rematchFilters }: { order: ShipmentOrderRow; rematchFilters?: Record<string, string> }) {
  const action = useAdminAction({ followRedirect: false });
  const items = order.items ?? [];
  const unmatchedCount = items.filter((i) => !i.product_id).length;
  const fullyMatched = items.length > 0 && unmatchedCount === 0;
  const units = items.reduce((s, i) => s + Number(i.quantity), 0);

  return (
    <li className="text-sm" data-order={order.tracking_number}>
      <div className="flex flex-wrap items-center gap-x-3 gap-y-1 bg-stone-50/80 px-4 py-2 text-xs">
        <span className="break-all font-mono text-[13px] font-semibold text-ink">{order.tracking_number}</span>
        {order.marketplace ? (
          <span className="inline-flex items-center gap-1.5 text-stone-700">
            <MarketplaceMark marketplace={order.marketplace} /> {order.store_name || order.marketplace}
          </span>
        ) : order.store_name ? (
          <span className="text-stone-700">{order.store_name}</span>
        ) : null}
        {order.order_number ? <span className="font-mono text-stone-500">· {order.order_number}</span> : null}
        {fullyMatched ? (
          <Badge tone="success">
            <Icons.circleCheck className="size-3" aria-hidden="true" /> SKU cocok
          </Badge>
        ) : (
          <Badge tone="warning">
            <Icons.warning className="size-3" aria-hidden="true" /> {unmatchedCount} SKU belum cocok
          </Badge>
        )}
        <span className="flex flex-wrap items-center gap-x-4 gap-y-1 text-stone-500 sm:ml-auto">
          {order.order_date ? (
            <span>
              Dipesan <span className="text-stone-700">{formatDateTime(order.order_date)}</span>
            </span>
          ) : null}
          <span>
            Diunggah <span className="text-stone-700">{formatDateTime(order.created_at)}</span>
          </span>
        </span>
      </div>
      <div className="grid gap-3 px-4 py-3 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_auto]">
        <div>
          <div className="space-y-1.5">
            {items.map((item) => (
              <div key={item.id} className="flex min-w-0 items-center gap-2">
                <Sku value={item.sku} className={cn("shrink-0", !item.product_id && "bg-red-50 text-red-700")} />
                <span className="min-w-0 flex-1 truncate text-xs text-stone-700">{item.product?.name ?? item.product_name ?? "Nama produk tidak tersedia"}</span>
                {!item.product_id ? <span className="whitespace-nowrap text-[11px] font-medium text-red-600">belum ada di master barang</span> : null}
                <span className="shrink-0 text-xs font-semibold tabular text-ink">{item.quantity}×</span>
              </div>
            ))}
          </div>
          {!fullyMatched && rematchFilters ? (
            <Can ability="imports.create">
              <div className="mt-2 flex flex-wrap items-center gap-2 rounded-lg bg-amber-50/70 px-3 py-2">
                <p className="min-w-0 flex-1 text-[11px] text-amber-800">Sudah mendaftarkan barangnya? Cocokkan ulang untuk memeriksa master barang terbaru.</p>
                <Button
                  variant="secondary"
                  size="sm"
                  loading={action.isPending}
                  onClick={() => action.mutate({ method: "POST", path: `/admin/imports/orders/${order.id}/rematch`, body: rematchFilters })}
                >
                  <Icons.refresh /> Cocokkan Ulang
                </Button>
              </div>
            </Can>
          ) : null}
        </div>
        <div className="text-xs">
          <p className="text-stone-800">{order.courier || "Tanpa ekspedisi"}</p>
          {order.shipping_method ? <p className="text-[11px] text-stone-500">{order.shipping_method}</p> : null}
          {order.buyer_name ? (
            <p className="mt-1 flex items-center gap-1 text-[11px] text-stone-500">
              <Icons.user className="size-3" aria-hidden="true" /> {order.buyer_name}
            </p>
          ) : null}
          {order.buyer_note ? (
            <p className="mt-1.5 max-w-xs rounded-md bg-amber-50 px-2 py-1 text-[11px] text-amber-800 ring-1 ring-inset ring-amber-200">
              <span className="font-semibold">Catatan pembeli:</span> {order.buyer_note}
            </p>
          ) : null}
        </div>
        <div className="whitespace-nowrap md:text-right">
          <p className="text-sm font-semibold text-ink">{formatNumber(units)} unit</p>
          <p className="text-[11px] text-stone-400">{items.length} baris SKU</p>
        </div>
      </div>
    </li>
  );
}
