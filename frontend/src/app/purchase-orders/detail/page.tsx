"use client";

import { MeasureSummary } from "@/components/domain/measure";
import type { MeasureTotal } from "@/lib/measure";
import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { ActionButton, PageShell, StatusBadge, TotalRow, formatQty } from "@/components/manufacturing/kit";
import { PurchaseOrderShareCard, originLabel, type PurchaseOrderShare } from "@/components/manufacturing/po-share";
import type { PurchaseBillRow, PurchaseOrderItemRow, PurchaseOrderRow } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatDateTime, formatRupiah } from "@/lib/format";
import { linkHref } from "@/lib/routes";

type Receipt = NonNullable<PurchaseOrderRow["receipts"]>[number];

export default function PurchaseOrderDetailPage() {
  const { id } = useQueryState();
  return (
    <PageShell<{ order: PurchaseOrderRow; share?: PurchaseOrderShare; measure?: MeasureTotal | null }>
      path={id ? `/admin/purchase-orders/${id}` : null}
      back="/purchase-orders"
      backLabel="Purchase Order"
      title={(d) =>
        d ? (
          <span className="inline-flex flex-wrap items-center gap-2">
            <span className="font-mono">{d.order.code}</span> <StatusBadge status={d.order.status} label={d.order.status_label} />
            {originLabel(d.order.origin) ? <Badge tone="purple">{originLabel(d.order.origin)}</Badge> : null}
          </span>
        ) : (
          "Memuat…"
        )
      }
      summary={(d) => `${d.order.supplier?.name ?? "-"} · ${formatDate(d.order.date)}`}
      actions={({ order }) => {
        const unbilled = order.items?.some((item) => item.unbilled_quantity > 0);
        return (
          <>
            {order.status === "draft" ? (
              <>
                <Can ability="purchase-orders.create">
                  <Button asChild size="sm" variant="secondary">
                    <Link href={`/purchase-orders/detail/edit?id=${order.id}`}>
                      <Icons.pencil /> Ubah
                    </Link>
                  </Button>
                </Can>
                <ActionButton ability="purchase-orders.update" path={`/admin/purchase-orders/${order.id}/place`} label="Pesan ke Pemasok" icon={<Icons.send />} variant="primary" confirm={{ title: "Pesan PO ini?", description: "Sesudah dipesan, PO tidak bisa diubah lagi dan penerimaan barang bisa dicatat." }} />
              </>
            ) : null}
            {order.can_receive ? (
              <Can ability="purchase-orders.receive">
                <Button asChild size="sm" variant="primary">
                  <Link href={`/purchase-orders/detail/receive?id=${order.id}`}>
                    <Icons.packageCheck /> Terima Barang
                  </Link>
                </Button>
              </Can>
            ) : null}
            {order.can_bill && unbilled ? (
              <Can ability="purchase-bills.create">
                <Button asChild size="sm" variant="secondary">
                  <Link href={`/purchase-orders/detail/bill?id=${order.id}`}>
                    <Icons.receipt /> Catat Tagihan
                  </Link>
                </Button>
              </Can>
            ) : null}
            {order.status === "partial" ? (
              <ActionButton ability="purchase-orders.update" path={`/admin/purchase-orders/${order.id}/close`} label="Tutup PO" icon={<Icons.ban />} confirm={{ title: "Tutup PO ini?", description: "Sisa barang yang belum datang tidak ditunggu lagi. Barang yang sudah diterima tetap bisa ditagih." }} />
            ) : null}
            {["draft", "ordered"].includes(order.status) && !order.receipts?.length ? (
              <ActionButton ability="purchase-orders.update" path={`/admin/purchase-orders/${order.id}/cancel`} label="Batalkan" icon={<Icons.circleX />} danger confirm={{ title: "Batalkan PO ini?", description: "PO yang dibatalkan tidak bisa dipakai lagi." }} />
            ) : null}
            {order.status === "draft" ? (
              <ActionButton ability="purchase-orders.create" method="DELETE" path={`/admin/purchase-orders/${order.id}`} label="Hapus" icon={<Icons.trash />} danger confirm={{ title: "Hapus PO draft ini?", description: "Draft akan dihapus permanen." }} />
            ) : null}
          </>
        );
      }}
    >
      {({ order, share, measure }) => (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div className="space-y-5 lg:col-span-2">
            <Card className="overflow-hidden">
              <CardHeader title="Barang" />
              <DataTable<PurchaseOrderItemRow>
                rows={order.items ?? []}
                rowKey={(item) => item.id}
                caption="Barang PO"
                columns={[
                  {
                    key: "item",
                    header: "Barang",
                    primary: true,
                    cell: (item) => (
                      <div>
                        <p className="font-medium text-ink">{item.item_name}</p>
                        <Badge tone={item.item_type === "material" ? "purple" : "info"}>{item.item_type === "material" ? "Bahan baku" : "Barang jadi"}</Badge>
                      </div>
                    ),
                  },
                  { key: "qty", header: "Dipesan", align: "right", cell: (item) => formatQty(item.quantity, item.unit) },
                  { key: "received", header: "Diterima", align: "right", cell: (item) => <span className={item.remaining_quantity > 0 ? "text-amber-700" : "text-emerald-700"}>{formatQty(item.received_quantity)}</span> },
                  { key: "billed", header: "Ditagih", align: "right", cell: (item) => formatQty(item.billed_quantity), hideOnMobile: true },
                  { key: "price", header: "Harga", align: "right", cell: (item) => (item.unit_price !== undefined ? formatRupiah(item.unit_price) : "-"), hideOnMobile: true },
                  { key: "amount", header: "Jumlah", align: "right", cell: (item) => (item.amount !== undefined ? formatRupiah(item.amount) : "-") },
                ]}
              />
              {order.total !== undefined ? (
                <div className="border-t border-line px-5 py-3">
                  <TotalRow label="Total PO" value={formatRupiah(order.total)} strong />
                </div>
              ) : null}
            </Card>

            <MeasureSummary
              total={measure}
              title="Berat & volume pesanan"
              hint={order.items?.some((item) => item.item_type === "material") ? "Hanya barang jadi; bahan baku tidak punya data berat & ukuran." : "Jumlah yang pas satu koli dihitung dengan berat & ukuran koli dari pemasok."}
            />

            <Card className="overflow-hidden">
              <CardHeader title="Penerimaan" description="Bahan masuk kartu stok bahan; barang jadi masuk lewat Barang Masuk otomatis." />
              <DataTable<Receipt>
                rows={order.receipts ?? []}
                rowKey={(r) => r.id}
                caption="Penerimaan"
                columns={[
                  { key: "code", header: "Nomor", primary: true, cell: (r) => <span className="font-mono text-sm">{r.code}</span> },
                  { key: "date", header: "Tanggal", cell: (r) => formatDate(r.date) },
                  { key: "note", header: "Surat jalan", cell: (r) => r.delivery_note ?? "-", hideOnMobile: true },
                  { key: "warehouse", header: "Gudang", cell: (r) => r.warehouse?.name ?? "-", hideOnMobile: true },
                  { key: "inbound", header: "Barang Masuk", cell: (r) => (r.inbound ? <Link className="text-brand-700 hover:underline" href={linkHref(`/admin/inbounds/${r.inbound.id}`)}>{r.inbound.code}</Link> : "-") },
                  { key: "total", header: "Nilai", align: "right", cell: (r) => (r.total !== undefined ? formatRupiah(r.total) : "-") },
                ]}
                empty={<p className="p-6 text-center text-sm text-stone-500">Belum ada barang diterima.</p>}
              />
            </Card>

            <Card className="overflow-hidden">
              <CardHeader title="Tagihan" />
              <DataTable<PurchaseBillRow>
                rows={order.bills ?? []}
                rowKey={(b) => b.id}
                onRowClick={(b) => (window.location.href = linkHref(`/admin/purchase-bills/${b.id}`))}
                caption="Tagihan"
                columns={[
                  { key: "code", header: "Nomor", primary: true, cell: (b) => <span className="font-mono text-sm">{b.code}</span> },
                  { key: "invoice", header: "Faktur", cell: (b) => b.invoice_number ?? "-" },
                  { key: "total", header: "Total", align: "right", cell: (b) => (b.total !== undefined ? formatRupiah(b.total) : "-") },
                  { key: "status", header: "Status", cell: (b) => <StatusBadge status={b.status} label={b.status_label} /> },
                ]}
                empty={<p className="p-6 text-center text-sm text-stone-500">Belum ada tagihan.</p>}
              />
            </Card>
          </div>
          <div className="space-y-5 lg:self-start">
          {share && order.status !== "cancelled" ? <PurchaseOrderShareCard share={share} isDraft={order.status === "draft"} /> : null}
          <Card>
            <CardHeader title="Keterangan" />
            <CardBody>
              <DescriptionList
                items={[
                  { label: "Pemasok", value: order.supplier?.name ?? "-" },
                  { label: "Gudang tujuan", value: order.warehouse?.name ?? "-" },
                  { label: "Tanggal PO", value: formatDate(order.date) },
                  { label: "Perkiraan datang", value: formatDate(order.expected_date) },
                  { label: "Referensi", value: order.reference ?? "-" },
                  { label: "Dipesan", value: formatDateTime(order.ordered_at) },
                  { label: "Dibuat oleh", value: order.user?.name ?? "-" },
                  { label: "Catatan", value: order.note ?? "-" },
                ]}
              />
            </CardBody>
          </Card>
          </div>
        </div>
      )}
    </PageShell>
  );
}
