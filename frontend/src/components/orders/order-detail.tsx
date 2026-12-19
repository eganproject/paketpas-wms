"use client";

import { useMeasureUnits } from "@/components/domain/measure";
import type { MeasureTotal } from "@/lib/measure";
import Link from "next/link";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { DescriptionList } from "@/components/ui/card";
import { formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import { cn } from "@/lib/utils";
import { MarketplaceMark } from "./marketplace-mark";
import { OrderCancelControl, OrderDeadlineControl } from "./order-controls";
import type { ShipmentOrderRow } from "./types";
import { STAGE_HINTS, STAGE_LABELS, deadlineSource, dmy, dmyHm, stageTone, toneOf } from "./utils";

/** Isi panel kanan satu pesanan: semua keterangan dari baris daftar, lengkap. */
export function OrderDetail({ order, twins = [], filters, parcel }: { order: ShipmentOrderRow; twins?: string[]; filters: Record<string, string>; parcel?: MeasureTotal }) {
  const { can } = useSession();
  const units = useMeasureUnits();
  const parcelKnown = Boolean(parcel && (parcel.weight_kg > 0 || parcel.cbm > 0));
  const stage = order.stage ?? "belum-qc";
  const items = order.items ?? [];

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center gap-1.5">
        <Badge tone={stageTone(stage)} title={STAGE_HINTS[stage]}>
          {STAGE_LABELS[stage]}
        </Badge>
        {twins.length ? <Badge tone="danger">Duplikat</Badge> : null}
        {order.order_kind ? <Badge>{order.order_kind}</Badge> : null}
        {order.is_priority ? <Badge tone="purple">Prioritas</Badge> : null}
        {order.deadline_state && stage !== "dikirim" && stage !== "batal" ? <Badge tone={toneOf(order.deadline_state.tone)}>{order.deadline_state.text}</Badge> : null}
      </div>
      {order.stage_detail ? <p className="text-sm text-stone-600">{order.stage_detail}</p> : null}
      {twins.length ? (
        <p className="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">
          Pesanan yang sama juga punya resi <span className="font-mono">{twins.join(", ")}</span>. Pastikan hanya satu resi yang dikirim; tandai batal resi yang tidak dipakai.
        </p>
      ) : null}

      <DescriptionList
        items={[
          { label: "No. resi", value: <span className="font-mono">{order.tracking_number}</span> },
          { label: "No. pesanan", value: <span className="font-mono">{order.order_number || "—"}</span> },
          {
            label: "Toko",
            value: (
              <span className="inline-flex items-center gap-1.5">
                <MarketplaceMark marketplace={order.marketplace} /> {order.store_name || order.marketplace || "Tanpa toko"}
              </span>
            ),
          },
          { label: "Ekspedisi", value: `${order.courier || "Tanpa ekspedisi"}${order.shipping_method ? ` · ${order.shipping_method}` : ""}` },
          { label: "Pembeli", value: order.buyer_name || "—" },
          { label: "Catatan pembeli", value: order.buyer_note ? <span className="italic">“{order.buyer_note}”</span> : null, hidden: !order.buyer_note },
          { label: "Kirim sebelum", value: order.ship_by ? <span title={deadlineSource(order)}>{dmyHm(order.ship_by)}</span> : "Belum ada batas" },
          { label: "Hitungan sistem", value: order.computed_ship_by ? dmyHm(order.computed_ship_by) : "belum ada" },
          { label: "Dipesan", value: dmy(order.order_date) },
          { label: "Dibayar", value: dmyHm(order.paid_at), hidden: !order.paid_at },
          { label: "Masuk ke Paketpas", value: dmyHm(order.created_at) },
          { label: "Status marketplace", value: order.order_status, hidden: !order.order_status },
          { label: "Pembatalan", value: order.cancellation_detail, hidden: !order.cancellation_detail },
          { label: "Stok", value: order.ready_label, hidden: !order.ready_label },
          {
            label: "Perkiraan berat paket",
            value: parcelKnown ? (
              <span title={`Berat barang ${units.w(parcel!.weight_kg)}, volumetrik ${units.w(parcel!.volumetric_kg)} (P×L×T ÷ ${parcel!.divisor}). Belum termasuk kardus/bubble wrap.`}>
                {units.w(parcel!.chargeable_kg)}
                <span className="text-stone-500"> · barang {units.w(parcel!.weight_kg)}</span>
                {parcel!.incomplete > 0 ? <span className="text-amber-700"> · {parcel!.incomplete} SKU tanpa data</span> : null}
              </span>
            ) : null,
            hidden: !parcelKnown,
          },
        ]}
      />

      <section>
        <h3 className="mb-2 text-[13px] font-semibold text-ink">Barang dipesan</h3>
        <ul className="divide-y divide-line rounded-lg border border-line">
          {items.map((item) => (
            <li key={item.id} className="flex items-start justify-between gap-3 px-3 py-2 text-sm">
              <span className="min-w-0">
                <span className={cn("block font-mono text-xs", item.product_id ? "text-ink" : "text-amber-700")}>{item.sku}</span>
                {item.product_name ? <span className="block text-xs text-stone-500">{item.product_name}</span> : null}
                {!item.product_id ? <span className="mt-0.5 inline-flex rounded bg-amber-100 px-1.5 py-px text-[10px] font-medium text-amber-800">Tidak ada di sistem</span> : null}
              </span>
              <span className="shrink-0 font-semibold tabular">×{item.quantity}</span>
            </li>
          ))}
        </ul>
        {items.length > 1 ? (
          <p className="mt-1.5 text-xs text-stone-500">
            {items.length} SKU · {formatNumber(order.total_quantity)} unit
          </p>
        ) : null}
      </section>

      <div className="flex flex-wrap items-center gap-2 border-t border-line pt-4">
        {order.outbound && stage === "belum-qc" && order.outbound.status !== "posted" && can("outbounds.scan") ? (
          <Button asChild size="sm">
            <Link href={linkHref(`/admin/outbounds/${order.outbound.id}/scan`)}>
              <Icons.scan /> Lanjutkan scan
            </Link>
          </Button>
        ) : null}
        {order.outbound && can("outbounds.view") ? (
          <Button asChild variant="secondary" size="sm">
            <Link href={linkHref(`/admin/outbounds/${order.outbound.id}`)}>
              <Icons.eye /> Dokumen {order.outbound.code}
            </Link>
          </Button>
        ) : null}
        <OrderDeadlineControl order={order} />
        <OrderCancelControl order={order} filters={filters} />
      </div>
    </div>
  );
}
