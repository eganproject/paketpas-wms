"use client";

import Link from "next/link";
import { useState } from "react";
import { usePrintLabels } from "@/components/channels/print-labels";
import { AccountSelect, type ChannelAccountRow } from "@/components/channels/shared";
import { Sku } from "@/components/domain/product";
import { Icons } from "@/components/icons";
import { Badge, type BadgeTone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime } from "@/lib/format";
import { buildUrl } from "@/lib/api";
import type { Paginated } from "@/lib/types";

export interface ChannelOrderRow {
  id: number;
  external_order_id: string;
  account: { id: number; name: string; channel: string } | null;
  status: string;
  ordered_at: string | null;
  ship_by_at: string | null;
  tracking_number: string | null;
  items: Array<{ id: number; quantity: number; sku: string | null; name: string | null; mapped: boolean }>;
  needs_mapping: boolean;
  warehouse: { tracking_number: string; stage_label: string } | null;
  error: string | null;
  can_arrange: boolean;
  can_fetch_label: boolean;
}

interface ChannelOrdersIndex {
  orders: Paginated<ChannelOrderRow>;
  accounts: ChannelAccountRow[];
  counts: Record<string, number> | [];
  statusLabels: Record<string, string>;
  shippingEnabled: boolean;
  shippingOn: boolean;
  maxBatch: number;
}

const STATUS_TONES: Record<string, BadgeTone> = {
  to_ship: "warning",
  cancelled: "danger",
  returned: "danger",
  shipped: "success",
  delivered: "success",
  completed: "success",
};

/** Apa langkah berikutnya untuk pesanan ini, dalam satu baris. */
function NextStep({ order }: { order: ChannelOrderRow }) {
  if (order.warehouse) {
    return (
      <Link href={`/orders?search=${encodeURIComponent(order.warehouse.tracking_number)}`} className="text-xs font-medium text-emerald-700 hover:underline" onClick={(e) => e.stopPropagation()}>
        Gudang: {order.warehouse.stage_label}
      </Link>
    );
  }
  if (order.status === "unpaid") return <span className="text-xs text-stone-500">Menunggu dibayar</span>;
  if (order.status !== "to_ship") return null;
  if (order.needs_mapping) {
    return (
      <Link href={`/channels/listings?status=unmapped${order.account ? `&account=${order.account.id}` : ""}`} className="text-xs font-medium text-amber-700 hover:underline" onClick={(e) => e.stopPropagation()}>
        Petakan SKU dulu
      </Link>
    );
  }
  if (!order.tracking_number) return <span className="text-xs text-amber-700">Menunggu resi (atur kirim)</span>;
  return <span className="text-xs text-stone-500">Masuk gudang saat sinkron berikutnya</span>;
}

export default function ChannelOrdersPage() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<ChannelOrdersIndex>("/admin/channels/orders", query);
  const ship = useAdminAction({ followRedirect: false });
  const labels = usePrintLabels();
  const confirm = useConfirm();
  const [selected, setSelected] = useState<Array<string | number>>([]);

  const header = <PageHeader title="Pesanan dari Toko" summary="Pesanan yang ditarik langsung dari toko Shopee dan TikTok Shop yang terhubung." />;

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-5">
        {header}
        <PageSkeleton />
      </div>
    );
  }

  const counts = Array.isArray(data.counts) ? {} : data.counts;
  const total = Object.values(counts).reduce((sum, n) => sum + Number(n), 0);
  const filtered = Boolean(get("search") || get("account") || get("status"));
  const rows = data.orders.data;
  const arrangeable = new Set(rows.filter((o) => o.can_arrange).map((o) => o.id));
  const printable = new Set(rows.filter((o) => o.can_fetch_label).map((o) => o.id));
  const selectableIds = new Set([...arrangeable, ...printable]);
  const chosen = selected.filter((id) => selectableIds.has(Number(id)));
  const chosenArrange = chosen.filter((id) => arrangeable.has(Number(id)));
  // Urutan cetak mengikuti urutan baris di tabel.
  const chosenPrint = rows.filter((o) => printable.has(o.id) && chosen.some((id) => Number(id) === o.id)).map((o) => o.id);

  const arrange = async (ids: number[], label: string) => {
    const ok = await confirm({
      title: label,
      description: "Marketplace langsung mengatur kurir dan menerbitkan resi. Langkah ini tidak bisa dibatalkan dari Paketpas.",
      confirmLabel: "Ya, atur kirim",
    });
    if (!ok) return;
    ship.mutate(
      ids.length === 1 ? { method: "POST", path: `/admin/channels/orders/${ids[0]}/ship` } : { method: "POST", path: "/admin/channels/orders/ship", body: { ids } },
      { onSuccess: () => setSelected([]) },
    );
  };

  const columns: Column<ChannelOrderRow>[] = [
    {
      key: "order",
      header: "Pesanan",
      primary: true,
      cell: (o) => (
        <div className="min-w-0">
          <p className="font-mono text-sm text-ink">{o.external_order_id}</p>
          <p className="text-xs text-stone-500">
            {o.account?.name ?? "—"} · {o.ordered_at ? formatDateTime(o.ordered_at) : "—"}
          </p>
        </div>
      ),
    },
    {
      key: "items",
      header: "Barang",
      cell: (o) => (
        <ul className="min-w-0 space-y-0.5 text-sm">
          {o.items.map((item) => (
            <li key={item.id} className={item.mapped ? undefined : "text-amber-700"}>
              {item.quantity}× <span className="font-mono">{item.sku ?? "—"}</span> <span className="text-stone-500">{item.name}</span>
              {item.mapped ? null : <span className="text-xs"> · SKU belum dipetakan</span>}
            </li>
          ))}
        </ul>
      ),
    },
    {
      key: "status",
      header: "Status",
      cell: (o) => <Badge tone={STATUS_TONES[o.status] ?? "neutral"}>{data.statusLabels[o.status] ?? o.status}</Badge>,
    },
    {
      key: "tracking",
      header: "Resi & langkah berikutnya",
      cell: (o) => (
        <div className="min-w-0 space-y-1">
          {o.tracking_number ? <Sku value={o.tracking_number} /> : <span className="text-sm text-stone-400">—</span>}
          <div>
            <NextStep order={o} />
          </div>
          {o.error ? <p className="text-xs text-red-700">{o.error}</p> : null}
          {o.can_arrange || o.can_fetch_label ? (
            <div className="flex flex-wrap gap-3 pt-0.5">
              {o.can_arrange ? (
                <button
                  type="button"
                  onClick={(e) => {
                    e.stopPropagation();
                    void arrange([o.id], `Atur kirim ${o.external_order_id}?`);
                  }}
                  className="text-xs font-medium text-ink underline-offset-2 hover:underline"
                >
                  Atur kirim
                </button>
              ) : null}
              {o.can_fetch_label ? (
                <a href={buildUrl(`/admin/channels/orders/${o.id}/label`)} target="_blank" rel="noreferrer" className="text-xs font-medium text-ink underline-offset-2 hover:underline">
                  Label
                </a>
              ) : null}
            </div>
          ) : null}
        </div>
      ),
    },
    { key: "ship_by", header: "Batas kirim", hideOnMobile: true, cell: (o) => (o.ship_by_at ? formatDateTime(o.ship_by_at) : "—") },
  ];

  return (
    <div className="space-y-5">
      {header}

      <Card className="p-4 text-[13px] leading-relaxed text-stone-600">
        Pesanan di sini langsung menahan stok untuk semua toko. Begitu resinya terbit dan semua SKU-nya terpetakan, pesanan otomatis masuk <span className="font-medium text-ink">Daftar Pesanan</span> dan bisa discan di QC Kemas.
        {data.shippingEnabled ? null : " Atur kirim masih dilakukan di Seller Center; resinya ikut tertarik saat sinkron berikutnya."}
      </Card>

      <Card className="space-y-3 p-3 sm:p-4">
        <Toolbar>
          <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="No. pesanan, resi, atau SKU" className="min-w-0 flex-1" />
          <AccountSelect accounts={data.accounts} value={get("account")} onChange={(account) => update({ account })} className="sm:w-52" />
        </Toolbar>
        <FilterChips
          label="Status pesanan"
          value={get("status")}
          onChange={(status) => update({ status })}
          chips={[{ value: "", label: "Semua status", count: total }, ...Object.entries(data.statusLabels).map(([value, label]) => ({ value, label, count: Number(counts[value] ?? 0) }))]}
        />
      </Card>

      {data.shippingOn && chosen.length > 0 ? (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-ink px-4 py-2.5 text-sm text-white">
          <span>{chosen.length} pesanan dipilih</span>
          <div className="flex flex-wrap gap-2">
            {chosenPrint.length > 0 ? (
              <Button
                size="sm"
                variant="secondary"
                loading={labels.pending}
                disabled={chosenPrint.length > data.maxBatch}
                onClick={() => void labels.print(chosenPrint)}
              >
                <Icons.printer /> Cetak {chosenPrint.length} label
              </Button>
            ) : null}
            {chosenArrange.length > 0 ? (
              <Button
                size="sm"
                variant="secondary"
                loading={ship.isPending}
                disabled={chosenArrange.length > data.maxBatch}
                onClick={() => void arrange(chosenArrange.map(Number), `Atur kirim ${chosenArrange.length} pesanan?`)}
              >
                <Icons.truck /> Atur kirim yang dipilih
              </Button>
            ) : null}
          </div>
        </div>
      ) : null}

      <Card className="overflow-hidden">
        {rows.length === 0 ? (
          <EmptyState
            icon={Icons.store}
            title={filtered ? "Tidak ada pesanan yang cocok" : "Belum ada pesanan dari toko"}
            description={filtered ? "Ubah pencarian atau saringan." : "Pesanan muncul setelah toko dihubungkan dan saklar tarik pesanan dinyalakan di Toko Marketplace."}
            action={
              filtered ? (
                <Button variant="secondary" size="sm" onClick={() => update({ search: null, account: null, status: null })}>
                  Hapus saringan
                </Button>
              ) : undefined
            }
          />
        ) : (
          <>
            <DataTable
              rows={rows}
              columns={columns}
              rowKey={(o) => o.id}
              caption="Pesanan dari toko"
              selectable={data.shippingOn && selectableIds.size > 0}
              selected={chosen}
              onSelectedChange={(keys) => setSelected(keys.filter((key) => selectableIds.has(Number(key))))}
            />
            <Pagination meta={data.orders.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pesanan" />
          </>
        )}
      </Card>
    </div>
  );
}
