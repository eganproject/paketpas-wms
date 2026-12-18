"use client";

import { hasManyWarehouses, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { useState } from "react";
import { ProductThumb } from "@/components/domain/product";
import { Icons } from "@/components/icons";
import { DateRangeFilter } from "@/components/orders/date-range-filter";
import { MarketplaceMark } from "@/components/orders/marketplace-mark";
import { packedPercent, type PackingRow, type PackingTotals } from "@/components/orders/packing-types";
import { PillFilter } from "@/components/orders/pill-filter";
import type { ShipmentOrderRow } from "@/components/orders/types";
import { useSort } from "@/components/orders/use-sort";
import { dmyHm, toneOf } from "@/components/orders/utils";
import { Can, useSession } from "@/components/session";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

type PackingType = "harian" | "semua" | "unggahan";

interface PackingData {
  list: { rows: PackingRow[]; totals: PackingTotals };
  rows: PackingRow[];
  show: string;
  mode: string;
  type: PackingType;
  due: string;
  skuRows: Paginated<PackingRow>;
  resi: Paginated<ShipmentOrderRow & { order_kind?: string | null }> | [];
  marketplaces: string[];
  stores: string[];
  couriers: string[];
  warehouses?: WarehouseOption[];
  /** Modul Lokasi Rak: gudang yang dipakai untuk saran rak ambil (null = tidak ada saran). */
  pick_warehouse?: number | null;
}

const TYPES: Array<{ value: PackingType; label: string; hint: string }> = [
  {
    value: "harian",
    label: "Harian (resi siap)",
    hint: "Resi Belum QC yang seluruh barangnya kebagian stok, diurutkan dari yang paling mendesak: prioritas (Instan, besok sampai, dikunci menurut TikTok), lalu batas kirim terdekat.",
  },
  { value: "semua", label: "Keseluruhan (belum diproses)", hint: "Semua resi yang belum dikirim dan belum mulai discan di QC Kemas, tanpa melihat stok. Untuk melihat total kebutuhan barang." },
  { value: "unggahan", label: "Per tanggal masuk", hint: "Resi menurut tanggal pesanan masuk ke Paketpas." },
];

const DUE = [
  { value: "", label: "Semua yang siap" },
  { value: "today", label: "Batas sampai hari ini" },
  { value: "tomorrow", label: "Sampai besok" },
  { value: "week", label: "Sampai 7 hari" },
];

const SHOW = [
  { value: "", label: "Semua barang" },
  { value: "sisa", label: "Masih ada sisa" },
  { value: "selesai", label: "Sudah lengkap" },
];

const STOCK: Record<string, { label: string; tone: "success" | "warning" | "danger" }> = {
  siap: { label: "Siap", tone: "success" },
  menunggu: { label: "Menunggu stok", tone: "warning" },
  sku: { label: "SKU tidak dikenal", tone: "danger" },
};


function OpenResi({ row }: { row: PackingRow }) {
  const [open, setOpen] = useState(false);
  const resi = row.open_resi ?? [];
  if (!resi.length) return null;
  const more = (row.open_orders ?? 0) - resi.length;
  return (
    <div className="mt-1">
      <button type="button" className="text-[11px] font-medium text-brand-700 hover:underline" aria-expanded={open} onClick={() => setOpen((v) => !v)}>
        {open ? "Sembunyikan resi" : `Lihat ${formatNumber(row.open_orders)} resi belum tuntas`}
      </button>
      {open ? (
        <p className="mt-1 max-w-xl break-words font-mono text-[11px] text-stone-600">
          {resi.join(", ")}
          {more > 0 ? `, dan ${formatNumber(more)} lainnya` : ""}
        </p>
      ) : null}
    </div>
  );
}

function Progress({ row }: { row: PackingRow }) {
  const pct = packedPercent(row.scanned, row.ordered);
  return (
    <div className="flex items-center gap-2">
      <div className="h-1.5 min-w-16 flex-1 overflow-hidden rounded-full bg-stone-100" role="progressbar" aria-label={`Progres ${row.sku}`} aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100}>
        <div className={cn("h-full rounded-full", pct === 100 ? "bg-emerald-500" : "bg-brand-500")} style={{ width: `${pct}%` }} />
      </div>
      <span className="w-9 text-right text-xs tabular text-stone-500">{pct}%</span>
    </div>
  );
}

export default function PackingListPage() {
  const { query, get, update } = useQueryState();
  const { setting } = useSession();
  const skuSort = useSort(["", "asc"], ["orders", "ordered", "scanned", "remaining"], "sku");
  const resiSort = useSort(["", "asc"], ["order_date"], "resi");
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<PackingData>("/admin/orders/packing-list", query);

  // Saringan baru: mulai lagi dari halaman pertama kedua daftar.
  const set = (changes: Record<string, string | null>) => update({ ...changes, sku: null, resi: null });

  const type = data?.type ?? ((get("jenis") as PackingType) || "harian");
  const mode = data?.mode ?? (get("per") === "barang" ? "barang" : "sku");
  const totals = data?.list.totals;
  const skuRows = data?.skuRows.data ?? [];
  const allRows = data?.list.rows ?? [];
  const resi = data && !Array.isArray(data.resi) ? data.resi : null;
  const percentDone = totals ? packedPercent(totals.scanned, totals.ordered) : 0;
  const resetVisible = ["search", "from", "to", "range"].some((key) => get(key));
  const firstItem = data?.skuRows.meta.from ?? 1;

  const pickType = (value: string) =>
    update({
      jenis: value,
      batas: null,
      show: null,
      search: null,
      from: null,
      to: null,
      range: null,
      sku: null,
      resi: null,
      sku_sort: null,
      sku_dir: null,
      resi_sort: null,
      resi_dir: null,
    });

  const columns: Column<PackingRow>[] = [
    {
      key: "no",
      header: "#",
      align: "right",
      hideOnMobile: true,
      width: "2.5rem",
      cell: (_row, index) => <span className="tabular text-stone-400">{firstItem + index}</span>,
    },
    {
      key: "sku",
      header: "SKU",
      sortKey: "sku",
      primary: true,
      cell: (row) => (
        <div className="flex items-start gap-3">
          <ProductThumb url={row.image_url} name={row.name ?? row.sku} />
          <div className="min-w-0">
            <span className={cn("block font-mono text-[13px]", row.matched ? "text-ink" : "text-amber-700")}>{row.sku}</span>
            {row.name ? <span className="block text-xs text-stone-500">{row.name}</span> : null}
            <div className="mt-0.5 flex flex-wrap gap-1">
              {!row.matched ? (
                <Badge tone="warning" title="SKU ini belum ada di master barang, jadi belum bisa discan di QC Kemas.">
                  SKU belum terdaftar
                </Badge>
              ) : null}
              {row.from_bundle ? (
                mode === "sku" ? (
                  <Badge title="SKU paket bundling. Lihat isinya dengan memilih Ringkas per: Barang di rak.">Paket bundling</Badge>
                ) : (
                  <Badge title="Sebagian unit berasal dari isi paket bundling.">Termasuk isi paket</Badge>
                )
              ) : null}
            </div>
            <OpenResi row={row} />
          </div>
        </div>
      ),
    },
    {
      key: "orders",
      header: <span title="Jumlah resi yang memuat barang ini">Resi</span>,
      mobileLabel: "Resi",
      sortKey: "orders",
      align: "right",
      cell: (row) => <span className="tabular text-stone-600">{formatNumber(row.orders)}</span>,
    },
    {
      key: "ordered",
      header: <span title="Jumlah SKU ini dari semua resi, dijumlahkan">Total Qty</span>,
      mobileLabel: "Total Qty",
      sortKey: "ordered",
      align: "right",
      cell: (row) => <span className="text-base font-semibold tabular text-ink">{formatNumber(row.ordered)}</span>,
    },
    {
      key: "scanned",
      header: <span title="Unit yang sudah discan di QC Kemas">Sudah QC</span>,
      mobileLabel: "Sudah QC",
      sortKey: "scanned",
      align: "right",
      cell: (row) => <span className="tabular text-emerald-700">{formatNumber(row.scanned)}</span>,
    },
    {
      key: "remaining",
      header: <span title="Unit yang belum discan di QC Kemas">Sisa</span>,
      mobileLabel: "Sisa",
      sortKey: "remaining",
      align: "right",
      cell: (row) => <span className={cn("font-semibold tabular", row.remaining > 0 ? "text-rose-700" : "text-stone-400")}>{formatNumber(row.remaining)}</span>,
    },
    { key: "progress", header: "Progres", sortKey: "progress", width: "10rem", cell: (row) => <Progress row={row} /> },
    ...(data?.pick_warehouse && setting("locations.pick_strategy") !== undefined
      ? [
          {
            key: "location",
            header: <span title="Rak tempat mengambil sisa yang belum dikemas, urut sesuai aturan ambil di Pengaturan Modul">Lokasi ambil</span>,
            mobileLabel: "Lokasi ambil",
            sortKey: "location",
            cell: (row: PackingRow) =>
              row.pick_label ? <span className="font-mono text-xs text-ink">{row.pick_label}</span> : <span className="text-xs text-stone-400">-</span>,
          } satisfies Column<PackingRow>,
        ]
      : []),
    ...(data?.pick_warehouse && setting("lots.method") !== undefined
      ? [
          {
            key: "lot",
            header: <span title="Batch yang diambil untuk sisa yang belum dikemas, urut sesuai metode FIFO/FEFO/LIFO di Pengaturan Modul">Batch ambil</span>,
            mobileLabel: "Batch ambil",
            cell: (row: PackingRow) =>
              row.lot_label ? (
                <span className={cn("font-mono text-xs", row.lot_label.includes("KEDALUWARSA") ? "text-red-700" : "text-ink")}>{row.lot_label}</span>
              ) : (
                <span className="text-xs text-stone-400">-</span>
              ),
          } satisfies Column<PackingRow>,
        ]
      : []),
  ];

  const sum = (key: "ordered" | "scanned" | "remaining") => allRows.reduce((total, row) => total + row[key], 0);

  const resiColumns: Column<ShipmentOrderRow & { order_kind?: string | null }>[] = [
    {
      key: "no",
      header: "#",
      align: "right",
      hideOnMobile: true,
      width: "2.5rem",
      cell: (_order, index) => <span className="tabular text-stone-400">{(resi?.meta.from ?? 1) + index}</span>,
    },
    {
      key: "resi",
      header: "No. Resi",
      sortKey: "resi",
      primary: true,
      cell: (order) => (
        <div>
          <span className="font-mono text-[13px] font-medium text-ink">{order.tracking_number}</span>
          <div className="mt-0.5 flex flex-wrap gap-1">
            {order.is_priority ? <Badge tone="purple">Prioritas</Badge> : null}
            {order.order_kind ? <Badge>{order.order_kind}</Badge> : null}
          </div>
        </div>
      ),
    },
    {
      key: "deadline",
      header: "Batas kirim",
      sortKey: "deadline",
      cell: (order) =>
        order.ship_by ? (
          <span className="inline-flex flex-wrap items-center gap-1.5 whitespace-nowrap">
            <span className="text-xs text-stone-700">{dmyHm(order.ship_by)}</span>
            {order.deadline_state ? <Badge tone={toneOf(order.deadline_state.tone)}>{order.deadline_state.text}</Badge> : null}
          </span>
        ) : (
          <Badge tone="warning">Belum ada batas</Badge>
        ),
    },
    {
      key: "order_date",
      header: "Tanggal pesanan",
      sortKey: "order_date",
      cell: (order) => <span className="whitespace-nowrap text-xs text-stone-500">{order.order_date ? dmyHm(order.order_date) : "—"}</span>,
    },
    {
      key: "items",
      header: "Isi",
      cell: (order) => (
        <div className="flex min-w-48 flex-wrap gap-1.5">
          {(order.items ?? []).map((item) => (
            <span key={item.id} className="inline-flex max-w-full items-center gap-1.5 rounded-md bg-stone-50 py-0.5 pl-0.5 pr-2 text-xs ring-1 ring-inset ring-line">
              <ProductThumb url={item.product?.image_url} name={item.product?.name ?? item.sku} size="xs" className="size-5 rounded" />
              <span className="truncate font-mono text-[11px] text-stone-700">{item.sku}</span>
              <span className="shrink-0 font-semibold tabular text-ink">×{formatNumber(item.quantity)}</span>
            </span>
          ))}
        </div>
      ),
    },
    ...(type === "semua"
      ? [
          {
            key: "stock",
            header: "Stok",
            cell: (order: ShipmentOrderRow) => {
              const stock = order.stock_status ? STOCK[order.stock_status] : null;
              return stock ? <Badge tone={stock.tone}>{stock.label}</Badge> : null;
            },
          } satisfies Column<ShipmentOrderRow & { order_kind?: string | null }>,
        ]
      : []),
  ];

  return (
    <div className="space-y-4">
      <PageHeader
        title="Packing List"
        summary="Harian: resi yang stoknya siap, paling mendesak lebih dulu. Keseluruhan: semua resi yang belum mulai diproses. Jumlah tiap SKU dijumlahkan, berikut sisanya yang belum lolos QC Kemas."
        actions={
          <>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/orders/packing-list/excel", query)} download title="Unduh daftar barang dan resi yang belum tuntas sesuai saringan yang aktif">
                <Icons.spreadsheet /> Unduh Excel
              </a>
            </Button>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/orders/packing-list/pdf", query)} download title="PDF siap cetak untuk packer, dengan gambar barang dan kotak centang">
                <Icons.download /> Unduh PDF
              </a>
            </Button>
            <Can ability="outbounds.scan">
              <Button asChild variant="primary">
                <Link href="/outbounds/marketplace">
                  <Icons.packageCheck /> QC Kemas
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <PillFilter
        label="Jenis"
        showAll={false}
        value={type}
        onChange={pickType}
        options={TYPES.map((t) => ({ value: t.value, label: t.label, title: t.hint }))}
      />

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard
          label="Resi"
          value={totals ? formatNumber(totals.orders) : "…"}
          hint={totals ? `${formatNumber(totals.orders_done)} lolos QC · ${formatNumber(totals.orders_open)} belum` : undefined}
          icon={<Icons.clipboard />}
          tone="brand"
        />
        <StatCard label="Unit Harus Dikemas" value={totals ? formatNumber(totals.ordered) : "…"} hint={totals ? `${formatNumber(totals.skus)} SKU berbeda` : undefined} icon={<Icons.boxes />} />
        <StatCard label="Sudah QC Kemas" value={totals ? formatNumber(totals.scanned) : "…"} hint={`${percentDone}% dari total unit`} icon={<Icons.circleCheck />} tone={totals && totals.ordered > 0 && percentDone === 100 ? "success" : "neutral"} />
        <StatCard
          label="Sisa Belum Dikemas"
          value={totals ? formatNumber(totals.remaining) : "…"}
          hint={totals?.unmatched ? `${formatNumber(totals.unmatched)} SKU belum terdaftar` : "Unit yang belum discan"}
          icon={<Icons.clock />}
          tone={totals?.unmatched ? "warning" : "neutral"}
        />
      </div>

      <Card className="overflow-hidden">
        <div className="space-y-2 border-b border-line px-3 pb-3 pt-4 text-sm sm:px-4">
          {data?.marketplaces.length ? (
            <PillFilter
              label="Marketplace"
              value={get("marketplace")}
              onChange={(marketplace) => set({ marketplace })}
              options={data.marketplaces.map((m) => ({ value: m, label: m, icon: <MarketplaceMark marketplace={m} /> }))}
            />
          ) : null}
          {data?.stores.length ? (
            <PillFilter
              label="Toko"
              limit={12}
              value={get("store")}
              onChange={(store) => set({ store })}
              options={data.stores.map((s) => ({ value: s, label: s, title: s, icon: <Icons.store className="size-3.5" aria-hidden="true" /> }))}
            />
          ) : null}
          {data && hasManyWarehouses(data.warehouses) ? (
            <PillFilter
              label="Gudang"
              value={get("warehouse")}
              onChange={(warehouse) => set({ warehouse })}
              options={(data.warehouses ?? []).map((w) => ({ value: String(w.id), label: w.name, title: w.name, icon: <Icons.warehouse className="size-3.5" aria-hidden="true" /> }))}
            />
          ) : null}
          {data?.couriers.length ? (
            <PillFilter
              label="Kurir"
              value={get("courier")}
              onChange={(courier) => set({ courier })}
              options={data.couriers.map((c) => ({ value: c, label: c, title: c, icon: <Icons.truck className="size-3.5" aria-hidden="true" /> }))}
            />
          ) : null}
          {type === "harian" ? <PillFilter label="Batas kirim" showAll={false} value={data?.due ?? get("batas")} onChange={(batas) => set({ batas })} options={DUE} /> : null}
          <PillFilter
            label="Ringkas per"
            showAll={false}
            value={mode === "barang" ? "barang" : ""}
            onChange={(per) => set({ per, sku_sort: null, sku_dir: null })}
            options={[
              { value: "", label: "SKU di resi", title: "SKU apa adanya seperti di resi. Paket bundling tetap satu baris." },
              { value: "barang", label: "Barang di rak (paket dipecah)", title: "Barang yang diambil dari rak. Paket bundling dipecah jadi isinya." },
            ]}
          />
          <PillFilter label="Tampilkan" showAll={false} value={data?.show ?? get("show")} onChange={(show) => set({ show })} options={SHOW} />
        </div>

        <div className="flex flex-col gap-3 border-b border-line p-3 sm:p-4 lg:flex-row lg:items-end">
          {type === "unggahan" ? <DateRangeFilter label="Tanggal pesanan masuk" resetKeys={["sku", "resi"]} /> : null}
          <SearchInput value={get("search")} onChange={(search) => set({ search })} placeholder="Cari SKU atau nama barang..." className="min-w-0 flex-1" />
          {resetVisible ? (
            <Button variant="ghost" onClick={() => set({ search: null, from: null, to: null, range: null })}>
              <Icons.close /> Reset
            </Button>
          ) : null}
        </div>


        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={skuRows}
            columns={columns}
            rowKey={(row) => `${row.product_id ?? "x"}-${row.sku}`}
            loading={isLoading || (isFetching && !data)}
            sort={skuSort.sort.key ? skuSort.sort : null}
            onSortChange={skuSort.onSortChange}
            caption="Barang yang harus dikemas"
            footer={
              allRows.length ? (
                <tr className="font-semibold">
                  <td />
                  <td className="px-4 py-3">Total {formatNumber(allRows.length)} SKU</td>
                  <td />
                  <td className="px-4 py-3 text-right tabular">{formatNumber(sum("ordered"))}</td>
                  <td className="px-4 py-3 text-right tabular text-emerald-700">{formatNumber(sum("scanned"))}</td>
                  <td className="px-4 py-3 text-right tabular text-rose-700">{formatNumber(sum("remaining"))}</td>
                  <td />
                </tr>
              ) : undefined
            }
            empty={
              <EmptyState
                icon={Icons.boxes}
                title="Tidak ada barang untuk dikemas"
                description={
                  type === "harian"
                    ? "Belum ada resi yang stoknya siap pada saringan ini. Cek resi Menunggu stok di halaman Pesanan."
                    : "Belum ada resi aktif pada saringan ini. Coba ganti tanggal."
                }
              />
            }
          />
        )}
        {allRows.length ? (
          <p className="border-t border-line px-4 py-2 text-xs font-semibold text-ink md:hidden">
            Total {formatNumber(allRows.length)} SKU · {formatNumber(sum("ordered"))} unit · <span className="text-emerald-700">{formatNumber(sum("scanned"))} QC</span> ·{" "}
            <span className="text-rose-700">{formatNumber(sum("remaining"))} sisa</span>
          </p>
        ) : null}
        {skuRows.length ? <Pagination meta={data?.skuRows.meta} onPageChange={(page) => update({ sku: String(page) }, { resetPage: false })} label="SKU" /> : null}
      </Card>

      {resi && resi.data.length ? (
        <Card className="overflow-hidden">
          <div className="border-b border-line px-4 py-3">
            <h2 className="text-sm font-semibold text-ink">Daftar resi {type === "harian" ? "yang dikerjakan" : "belum diproses"}</h2>
            <p className="mt-0.5 text-xs text-stone-500">Bawaannya urut prioritas lalu batas kirim terdekat. Ambil labelnya dari rak tunggu sesuai tanggal pesanan.</p>
          </div>
          <DataTable
            rows={resi.data}
            columns={resiColumns}
            rowKey={(order) => order.id}
            sort={resiSort.sort.key ? resiSort.sort : null}
            onSortChange={resiSort.onSortChange}
            caption="Daftar resi"
          />
          <Pagination meta={resi.meta} onPageChange={(page) => update({ resi: String(page) }, { resetPage: false })} label="resi" />
        </Card>
      ) : null}
    </div>
  );
}
