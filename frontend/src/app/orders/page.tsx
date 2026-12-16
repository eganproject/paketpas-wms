"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { DateRangeFilter } from "@/components/orders/date-range-filter";
import { MarketplaceMark } from "@/components/orders/marketplace-mark";
import { OrderCancelControl, OrderDeadlineControl, ORDER_FILTER_KEYS } from "@/components/orders/order-controls";
import { OrderDetail } from "@/components/orders/order-detail";
import { PillFilter } from "@/components/orders/pill-filter";
import { ToggleChip } from "@/components/orders/toggle-chip";
import { UnknownSkusAlert, type UnknownSku } from "@/components/orders/unknown-skus";
import type { ShipmentOrderRow } from "@/components/orders/types";
import { STAGE_HINTS, STAGE_LABELS, deadlineSource, dmy, dmyHm, pickFilled, stageTone, toneOf } from "@/components/orders/utils";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { FilterChips, SearchInput } from "@/components/ui/filters";
import { Select, Textarea } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { Tooltip } from "@/components/ui/tooltip";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface OrdersIndex {
  orders: Paginated<ShipmentOrderRow>;
  stage: string;
  onlyDuplicates: boolean;
  counts: Record<string, number>;
  duplicates: number;
  planCounts: Record<string, number>;
  explicitDate: boolean;
  unmatched: number;
  unknownSkus: UnknownSku[];
  twins: Record<string, string[]> | unknown[];
  marketplaces: string[];
  stores: string[];
  couriers: string[];
  searchTerms: number;
}

const SEARCH_FIELDS = [
  { value: "", label: "Semua kolom" },
  { value: "tracking_number", label: "No. Resi" },
  { value: "order_number", label: "No. Pesanan" },
  { value: "buyer_name", label: "Nama Pembeli" },
  { value: "sku", label: "SKU" },
];

const SORTS = [
  { value: "", label: "Terbaru diunggah" },
  { value: "deadline", label: "Batas kirim terdekat" },
  { value: "oldest", label: "Terlama diunggah" },
  { value: "order_date_desc", label: "Tanggal pesanan terbaru" },
  { value: "order_date_asc", label: "Tanggal pesanan terlama" },
];

type PlanTone = "emerald" | "amber" | "rose" | "violet";

const PLAN: Array<{ key: string; label: string; hint: string; tone: PlanTone }> = [
  { key: "ready.siap", label: "Siap dikemas", tone: "emerald", hint: "Resi Belum QC yang seluruh barangnya kebagian stok. Stok dibagi ke resi yang paling mendesak lebih dulu (prioritas, batas kirim, lalu waktu bayar). Ambil labelnya dari rak dan kerjakan di QC Kemas." },
  { key: "ready.menunggu", label: "Menunggu stok", tone: "amber", hint: "Resi Belum QC yang barangnya belum cukup. Keterangan di baris pesanan menyebut SKU yang kurang." },
  { key: "deadline.overdue", label: "Lewat batas", tone: "rose", hint: "Belum dikirim padahal batas kirimnya sudah lewat." },
  { key: "deadline.today", label: "Sampai hari ini", tone: "rose", hint: "Batas kirim hari ini atau sudah lewat." },
  { key: "deadline.tomorrow", label: "Sampai besok", tone: "amber", hint: "Batas kirim paling lambat besok." },
  { key: "deadline.priority", label: "Prioritas", tone: "violet", hint: "Pengiriman Instan / besok sampai, atau dikunci menurut TikTok." },
  { key: "deadline.missing", label: "Belum ada batas kirim", tone: "amber", hint: "Pesanan PO yang barangnya belum punya lama PO pada waktu bayarnya. Isi lama PO di menu Lama PO." },
  { key: "deadline.mismatch", label: "Beda dengan TikTok", tone: "rose", hint: "TikTok meminta dikirim hari ini, tetapi hitungan lama PO di sistem lebih lambat. Betulkan lama PO barangnya di menu Lama PO." },
];

/** Daftar resi lain dari nomor pesanan yang sama. */
function twinsOf(twins: OrdersIndex["twins"] | undefined, order: ShipmentOrderRow): string[] {
  if (!twins || Array.isArray(twins) || !order.order_number) return [];
  return (twins[order.order_number] ?? []).filter((resi) => resi !== order.tracking_number);
}

export default function OrdersPage() {
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<OrdersIndex>("/admin/orders", query);

  const orders = data?.orders.data ?? [];
  const counts = data?.counts ?? {};
  const total = Object.values(counts).reduce((sum, n) => sum + (Number(n) || 0), 0);
  const filters = pickFilled(query, ORDER_FILTER_KEYS);
  const searchTerms = data?.searchTerms ?? 0;

  const [multi, setMulti] = useState(false);
  const [multiText, setMultiText] = useState("");
  useEffect(() => {
    if (searchTerms > 1) {
      setMulti(true);
      setMultiText(get("search"));
    }
  }, [searchTerms, get]);

  const openRow = orders.find((o) => String(o.id) === open);
  const openOrder = (id: number | null) => update({ buka: id }, { resetPage: false, replace: false });
  const hasSearch = ["search", "search_by", "from", "to", "range", "sort"].some((key) => get(key));

  const togglePlan = (key: string) => {
    const [param, value] = key.split(".");
    const active = get(param) === value;
    update({ [param]: active ? null : value, sort: active ? get("sort") || null : get("sort") || "deadline" });
  };

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pesanan"
        summary="Semua resi hasil import dan posisinya di gudang: belum QC, sudah QC (menunggu serah terima), dikirim, atau dibatalkan."
        actions={
          <>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/orders/export", query)} download title="Unduh pesanan dan isi barangnya sesuai tab dan saringan yang aktif">
                <Icons.download /> Unduh Excel
              </a>
            </Button>
            <Button asChild variant="secondary">
              <Link href="/orders/priority" title="Unggah pesanan yang di TikTok harus dikirim hari ini">
                <Icons.clock /> Harus Dikirim TikTok
              </Link>
            </Button>
            <Can ability="imports.create">
              <Button asChild variant="secondary">
                <Link href="/imports/create">
                  <Icons.import /> Import Resi
                </Link>
              </Button>
            </Can>
            <Can ability="outbounds.scan">
              <Button asChild>
                <Link href={linkHref("/admin/outbounds/marketplace")}>
                  <Icons.packageCheck /> QC Kemas
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <FilterChips
        label="Tahap gudang"
        value={get("stage")}
        onChange={(stage) => update({ stage, status: null })}
        chips={[
          { value: "", label: <span title="Seluruh pesanan sesuai filter yang sedang dipakai, dari Belum QC sampai Dibatalkan.">Semua</span>, count: data ? total : undefined },
          ...(Object.keys(STAGE_LABELS) as Array<keyof typeof STAGE_LABELS>).map((stage) => ({
            value: stage,
            label: <span title={STAGE_HINTS[stage]}>{STAGE_LABELS[stage]}</span>,
            count: data ? (counts[stage] ?? 0) : undefined,
          })),
        ]}
      />

      <div className="space-y-2.5">
        <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Perlu dicek">
          <span className="mr-1 text-[11px] font-medium uppercase tracking-wide text-stone-500" title="Penanda pesanan yang perlu diperiksa orang. Bisa dipakai bersama tab status mana pun; klik lagi untuk melepas.">
            Perlu dicek
          </span>
          <ToggleChip
            tone="rose"
            active={get("duplicate") === "1"}
            count={data?.duplicates ?? 0}
            onClick={() => update({ duplicate: get("duplicate") === "1" ? null : 1 })}
            icon={<Icons.warning />}
            hint="Satu nomor pesanan punya lebih dari satu resi, biasanya karena resi dicetak ulang. Resi lama masih menunggu dipacking, jadi pesanannya berisiko dikirim dua kali. Tandai batal resi yang lama dari baris pesanannya."
          >
            Resi Duplikat
          </ToggleChip>
          <ToggleChip
            tone="amber"
            active={get("unmatched") === "1"}
            count={data?.unmatched ?? 0}
            onClick={() => update({ unmatched: get("unmatched") === "1" ? null : 1 })}
            icon={<Icons.package />}
            hint="Pesanan yang resinya memuat SKU yang tidak ada di master barang. Daftarkan SKU-nya di menu Barang; resinya langsung tertaut."
          >
            SKU tidak dikenal
          </ToggleChip>
        </div>
        <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label="Pengiriman">
          <span className="mr-1 text-[11px] font-medium uppercase tracking-wide text-stone-500" title="Kesiapan stok dan batas kirim resi yang belum dikirim. Tanpa tanggal unggah yang dipilih sendiri, dihitung atas seluruh resi.">
            Pengiriman
          </span>
          {PLAN.map((plan) => {
            const [param, value] = plan.key.split(".");
            return (
              <ToggleChip key={plan.key} tone={plan.tone} active={get(param) === value} count={data?.planCounts?.[plan.key] ?? 0} onClick={() => togglePlan(plan.key)} hint={plan.hint}>
                {plan.label}
              </ToggleChip>
            );
          })}
        </div>
      </div>

      {data && data.unknownSkus.length > 0 ? (
        <UnknownSkusAlert
          unknownSkus={data.unknownSkus}
          unmatched={data.unmatched}
          query={query}
          showOrdersButton={get("unmatched") !== "1"}
          onShowOrders={() => update({ unmatched: 1 })}
          onPickSku={(sku) => update({ search: sku, search_by: "sku", unmatched: null })}
          rematchBody={{ return: "orders", ...filters }}
        />
      ) : null}

      <Card className="overflow-hidden">
        <div className="space-y-2 border-b border-line p-3 sm:p-4">
          {data?.marketplaces.length ? (
            <PillFilter
              label="Marketplace"
              value={get("marketplace")}
              onChange={(marketplace) => update({ marketplace })}
              options={data.marketplaces.map((m) => ({ value: m, label: m, icon: <MarketplaceMark marketplace={m} /> }))}
            />
          ) : null}
          {data?.stores.length ? (
            <PillFilter
              label="Toko"
              limit={12}
              value={get("store")}
              onChange={(store) => update({ store })}
              options={data.stores.map((s) => ({ value: s, label: s, title: s, icon: <Icons.store className="size-3.5" aria-hidden="true" /> }))}
            />
          ) : null}
          {data?.couriers.length ? (
            <PillFilter
              label="Kurir"
              value={get("courier")}
              onChange={(courier) => update({ courier })}
              options={data.couriers.map((c) => ({ value: c, label: c, title: c, icon: <Icons.truck className="size-3.5" aria-hidden="true" /> }))}
            />
          ) : null}
        </div>

        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <div className="flex flex-col gap-2 sm:flex-row sm:items-start">
            <Select aria-label="Cari berdasarkan" value={get("search_by")} onChange={(e) => update({ search_by: e.target.value })} options={SEARCH_FIELDS} className="sm:w-40" />
            {multi ? (
              <form
                className="flex min-w-0 flex-1 flex-col gap-2"
                onSubmit={(e) => {
                  e.preventDefault();
                  update({ search: multiText.trim() });
                }}
              >
                <Textarea
                  aria-label="Cari banyak nomor sekaligus"
                  rows={4}
                  value={multiText}
                  onChange={(e) => setMultiText(e.target.value)}
                  onKeyDown={(e) => {
                    if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) {
                      e.preventDefault();
                      update({ search: multiText.trim() });
                    }
                  }}
                  placeholder="Tempel banyak nomor resi / pesanan / SKU, satu per baris. Ctrl+Enter untuk cari."
                  className="font-mono text-xs"
                />
                <div className="flex gap-2">
                  <Button type="submit" size="sm">
                    <Icons.search /> Cari
                  </Button>
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => {
                      const single = multiText.split(/[\r\n]+/).filter(Boolean).join(", ");
                      setMulti(false);
                      update({ search: single });
                    }}
                  >
                    <Icons.list /> Kembali ke cari satu
                  </Button>
                </div>
              </form>
            ) : (
              <div
                className="flex min-w-0 flex-1 items-center gap-2"
                onPasteCapture={(e) => {
                  const text = e.clipboardData.getData("text");
                  if (/[\r\n]/.test(text.trim())) {
                    e.preventDefault();
                    setMultiText(text.trim());
                    setMulti(true);
                  }
                }}
              >
                <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari no. resi, no. pesanan, pembeli, toko, atau SKU..." className="min-w-0 flex-1" />
                <Button
                  variant="ghost"
                  size="icon"
                  aria-label="Cari banyak sekaligus (satu per baris)"
                  title="Cari banyak sekaligus (satu per baris)"
                  onClick={() => {
                    setMultiText(
                      get("search")
                        .split(/\s*[,;]\s*/)
                        .filter(Boolean)
                        .join("\n"),
                    );
                    setMulti(true);
                  }}
                >
                  <Icons.list />
                </Button>
              </div>
            )}
          </div>

          <div className="flex flex-col gap-3 lg:flex-row lg:items-end">
            <div className="min-w-0">
              <DateRangeFilter label="Tanggal unggah berkas" />
              {data && !data.explicitDate && (get("ready") || get("deadline")) ? (
                <p className="mt-1 text-[11px] text-stone-500">Penanda pengiriman aktif: mencari di semua tanggal unggah.</p>
              ) : null}
            </div>
            <div className="flex flex-wrap items-center gap-2 lg:ml-auto">
              <label htmlFor="order-sort" className="text-xs text-stone-500">
                Urutkan
              </label>
              <Select id="order-sort" value={get("sort")} onChange={(e) => update({ sort: e.target.value })} options={SORTS} className="w-52" />
              {hasSearch ? (
                <Button
                  variant="ghost"
                  onClick={() => {
                    setMulti(false);
                    setMultiText("");
                    update({ search: null, search_by: null, from: null, to: null, range: null, sort: null });
                  }}
                >
                  <Icons.close /> Reset
                </Button>
              ) : null}
            </div>
          </div>

          {searchTerms > 1 ? (
            <p className="flex items-center gap-1 text-xs text-stone-500">
              <Icons.info className="size-4" aria-hidden="true" /> Mencari {searchTerms} nomor sekaligus (cocok persis). Ditemukan {formatNumber(data?.orders.meta.total)} pesanan.
            </p>
          ) : null}
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : isLoading || (isFetching && !data) ? (
          <div className="space-y-3 p-4" aria-busy="true">
            {Array.from({ length: 4 }).map((_, i) => (
              <Skeleton key={i} className="h-28 w-full" />
            ))}
          </div>
        ) : orders.length === 0 ? (
          <EmptyState
            icon={Icons.cart}
            title="Belum ada pesanan"
            description="Pesanan muncul di sini setelah berkas resi dari TikTok Shop atau Shopee diimport. Coba ubah tanggal atau filter bila sudah pernah import."
          />
        ) : (
          <ul className={cn("divide-y divide-line", isFetching && "opacity-70")} aria-label="Daftar pesanan">
            {orders.map((order) => (
              <OrderListItem key={order.id} order={order} twins={twinsOf(data?.twins, order)} filters={filters} canScan={can("outbounds.scan")} canViewOutbound={can("outbounds.view")} onOpen={() => openOrder(order.id)} active={open === String(order.id)} />
            ))}
          </ul>
        )}
        <Pagination meta={data?.orders.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pesanan" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? openOrder(null) : undefined)}
        title={openRow ? openRow.tracking_number : "Detail pesanan"}
        breadcrumb={
          <>
            Pesanan <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.order_number ?? `#${open}`}</span>
          </>
        }
      >
        {openRow ? <OrderDetail order={openRow} twins={twinsOf(data?.twins, openRow)} filters={filters} /> : <p className="text-sm text-stone-500">Pesanan tidak ada di halaman ini.</p>}
      </Sheet>
    </div>
  );
}

function OrderListItem({
  order,
  twins,
  filters,
  canScan,
  canViewOutbound,
  onOpen,
  active,
}: {
  order: ShipmentOrderRow;
  twins: string[];
  filters: Record<string, string>;
  canScan: boolean;
  canViewOutbound: boolean;
  onOpen: () => void;
  active: boolean;
}) {
  const stage = order.stage ?? "belum-qc";
  const items = order.items ?? [];
  const unmatched = Array.from(new Set(order.unmatched_skus ?? []));
  const showDeadline = order.ship_by && stage !== "dikirim" && stage !== "batal" && order.deadline_state;

  return (
    <li className={cn("text-sm", twins.length > 0 && "bg-red-50/40", active && "ring-2 ring-inset ring-brand-200")} data-order={order.tracking_number}>
      <div className="flex flex-wrap items-center gap-x-4 gap-y-1 bg-stone-50/80 px-4 py-2 text-xs">
        <button type="button" onClick={onOpen} className="font-mono text-[13px] font-semibold text-ink underline-offset-4 hover:underline" title="Nomor resi · buka detail">
          {order.tracking_number}
        </button>
        <span className="flex min-w-0 items-center gap-1.5 text-stone-700">
          <MarketplaceMark marketplace={order.marketplace} />
          <span className="max-w-56 truncate">{order.store_name || order.marketplace || "Tanpa toko"}</span>
          {order.order_number ? (
            <span className="font-mono text-stone-500" title="Nomor pesanan">
              · {order.order_number}
            </span>
          ) : null}
        </span>
        {twins.length ? (
          <span className="inline-flex items-center gap-1 font-medium text-red-700" title={`Pesanan yang sama juga punya resi: ${twins.join(", ")}`}>
            <Icons.warning className="size-3.5" aria-hidden="true" /> Resi duplikat: <span className="font-mono">{twins.join(", ")}</span>
          </span>
        ) : null}
        {unmatched.length ? (
          <span className="inline-flex items-center gap-1 font-medium text-amber-700">
            <Icons.warning className="size-3.5" aria-hidden="true" /> SKU tidak dikenal: <span className="font-mono">{unmatched.join(", ")}</span>
          </span>
        ) : null}
        <span className="flex flex-wrap items-center gap-x-4 gap-y-1 text-stone-500 sm:ml-auto">
          {showDeadline && order.deadline_state ? (
            <span className="inline-flex items-center gap-1" title={deadlineSource(order)}>
              Kirim sebelum <span className="font-medium text-stone-800">{dmyHm(order.ship_by)}</span>
              <Badge tone={toneOf(order.deadline_state.tone)}>{order.deadline_state.text}</Badge>
            </span>
          ) : null}
          {order.order_date ? (
            <span title="Tanggal pesanan di marketplace">
              Dipesan <span className="text-stone-700">{dmy(order.order_date)}</span>
            </span>
          ) : null}
          <span title="Waktu resi diimport">
            Diunggah <span className="text-stone-700">{dmyHm(order.created_at)}</span>
          </span>
        </span>
      </div>

      <div className="grid gap-3 px-4 py-3 md:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1.2fr)_auto]">
        <div>
          <p className="mb-1 text-[11px] text-stone-400 md:sr-only">Barang dipesan</p>
          <ul className="space-y-1">
            {items.map((item) => (
              <li key={item.id} className="flex items-start justify-between gap-3 text-xs">
                <span className="min-w-0">
                  <span className={cn("block truncate font-mono", item.product_id ? "text-stone-900" : "text-amber-700")} title={item.product_name ?? undefined}>
                    {item.sku}
                  </span>
                  {!item.product_id ? (
                    <span className="mt-0.5 inline-flex rounded bg-amber-100 px-1.5 py-px text-[10px] font-medium text-amber-800" title="SKU ini tidak ada di master barang (bukan barang satuan maupun paket bundling), jadi tidak bisa ditarik saat QC. Daftarkan SKU-nya di menu Barang.">
                      Tidak ada di sistem
                    </span>
                  ) : null}
                  {item.product_name ? <span className="block truncate text-[11px] text-stone-400">{item.product_name}</span> : null}
                </span>
                <span className="shrink-0 font-medium tabular text-stone-700">×{item.quantity}</span>
              </li>
            ))}
          </ul>
          {items.length > 1 ? (
            <p className="mt-1.5 text-[11px] text-stone-400">
              {items.length} SKU · {formatNumber(order.total_quantity)} unit
            </p>
          ) : null}
        </div>

        <div className="text-xs">
          <p className="mb-1 text-[11px] text-stone-400 md:sr-only">Pengiriman</p>
          <p className="text-stone-800">{order.courier || "Tanpa ekspedisi"}</p>
          {order.shipping_method ? <p className="text-[11px] text-stone-500">{order.shipping_method}</p> : null}
          {order.buyer_name ? (
            <p className="mt-1 flex items-center gap-1 text-[11px] text-stone-500">
              <Icons.user className="size-3" aria-hidden="true" /> {order.buyer_name}
            </p>
          ) : null}
          {order.buyer_note ? (
            <p className="mt-1 max-w-56 text-[11px] italic text-stone-500" title="Catatan pembeli">
              “{order.buyer_note.length > 80 ? `${order.buyer_note.slice(0, 77)}...` : order.buyer_note}”
            </p>
          ) : null}
        </div>

        <div className="text-xs">
          <p className="mb-1 text-[11px] text-stone-400 md:sr-only">Status gudang</p>
          <div className="flex flex-wrap items-center gap-1">
            <Badge tone={stageTone(stage)} title={STAGE_HINTS[stage]}>
              {STAGE_LABELS[stage]}
            </Badge>
            {twins.length ? (
              <Badge tone="danger" title={`Pesanan yang sama juga punya resi ${twins.join(", ")}. Pastikan hanya satu resi yang dikirim.`}>
                Duplikat
              </Badge>
            ) : null}
          </div>
          {order.stage_detail ? <p className="mt-1 max-w-64 text-[11px] text-stone-500">{order.stage_detail}</p> : null}
          {stage === "belum-qc" && order.stock_status ? (
            <div className="mt-1.5" data-stock-status={order.stock_status}>
              {order.stock_status === "siap" ? (
                <Badge tone="success" title="Semua barangnya kebagian stok. Stok dibagi ke resi yang paling mendesak lebih dulu.">
                  Siap dikemas
                </Badge>
              ) : order.stock_status === "menunggu" ? (
                <>
                  <Badge tone="warning">Menunggu stok</Badge>
                  {order.stock_note ? <p className="mt-0.5 max-w-64 text-[11px] text-amber-700">{order.stock_note}</p> : null}
                </>
              ) : null}
            </div>
          ) : null}
          {order.is_open ? (
            <div className="mt-1.5 flex flex-wrap items-center gap-1">
              {order.order_kind ? <Badge>{order.order_kind}</Badge> : null}
              {order.is_priority ? (
                <Badge tone="purple" title={order.ship_by_source === "tiktok" ? "Dikunci menurut TikTok: harus dikirim hari ini." : `Pengiriman ${order.shipping_method ?? ""}: kirim hari yang sama.`}>
                  Prioritas
                </Badge>
              ) : null}
              {order.differs_from_tiktok ? (
                <Badge tone="danger" title={`Hitungan sistem: ${order.computed_ship_by ? dmyHm(order.computed_ship_by) : "belum ada"}. TikTok meminta lebih cepat. Betulkan lama PO barangnya.`}>
                  Beda dgn TikTok
                </Badge>
              ) : !order.ship_by ? (
                <Badge tone="warning" title="Barangnya belum punya lama PO yang berlaku pada waktu bayar pesanan ini. Isi di menu Lama PO.">
                  Lama PO belum diisi
                </Badge>
              ) : null}
            </div>
          ) : null}
          {order.order_status ? (
            <p className="mt-1 text-[11px] text-stone-400" title="Status di marketplace saat diimport (hanya keterangan)">
              Marketplace: {order.order_status}
            </p>
          ) : null}
        </div>

        <div className="flex flex-wrap items-start gap-0.5 md:justify-end">
          {order.outbound && stage === "belum-qc" && order.outbound.status !== "posted" && canScan ? (
            <Tooltip content="Lanjutkan scan di QC Kemas">
              <Button asChild variant="ghost" size="icon-sm">
                <Link href={linkHref(`/admin/outbounds/${order.outbound.id}/scan`)} aria-label={`Lanjutkan scan ${order.tracking_number} di QC Kemas`}>
                  <Icons.scan />
                </Link>
              </Button>
            </Tooltip>
          ) : null}
          {order.outbound && canViewOutbound ? (
            <Tooltip content={`Dokumen ${order.outbound.code}`}>
              <Button asChild variant="ghost" size="icon-sm">
                <Link href={linkHref(`/admin/outbounds/${order.outbound.id}`)} aria-label={`Dokumen ${order.outbound.code}`}>
                  <Icons.eye />
                </Link>
              </Button>
            </Tooltip>
          ) : null}
          {order.import ? (
            <Tooltip content="Batch import asal resi ini">
              <Button asChild variant="ghost" size="icon-sm">
                <Link href={`/imports/detail?id=${order.import.id}`} aria-label={`Batch import asal resi ${order.tracking_number}`}>
                  <Icons.import />
                </Link>
              </Button>
            </Tooltip>
          ) : null}
          <OrderDeadlineControl order={order} />
          <OrderCancelControl order={order} filters={filters} />
        </div>
      </div>
    </li>
  );
}
