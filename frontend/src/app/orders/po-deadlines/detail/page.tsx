"use client";

import Link from "next/link";
import { useMemo } from "react";
import { ProductThumb } from "@/components/domain/product";
import { Icons } from "@/components/icons";
import { DeadlineOrdersTable } from "@/components/orders/deadline-orders";
import { DEADLINE_CARRY, diffDays, dayLabel, isoDay, longDay, shiftDay } from "@/components/orders/deadline-utils";
import { packedPercent, type PackingRow, type PackingTotals } from "@/components/orders/packing-types";
import type { ShipmentOrderRow } from "@/components/orders/types";
import { pickFilled } from "@/components/orders/utils";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

type Listish<T> = T[] | Record<string, T>;

interface DayData {
  day: string;
  now: string;
  kind: string;
  stage: string;
  mode: "barang" | "sku";
  summary: { total: number; ready: number; waiting: number; done: number; overdue: number; priority: number };
  totals: PackingTotals;
  products: Listish<PackingRow & { stock: number | null }>;
  stores: Listish<{ label: string; total: number }>;
  couriers: Listish<{ label: string; total: number }>;
  leadTimes: Listish<{ po_days: number | null; total: number }>;
  orders: Paginated<ShipmentOrderRow>;
}

function asList<T>(value: Listish<T> | null | undefined): T[] {
  if (!value) return [];
  return Array.isArray(value) ? value : Object.values(value);
}

function search(params: Record<string, string | null | undefined>): string {
  const query = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => value && query.set(key, value));
  const text = query.toString();
  return text ? `?${text}` : "";
}

function Breakdown({ title, rows, icon: Icon }: { title: string; rows: Array<{ label: string; total: number }>; icon?: typeof Icons.truck }) {
  const max = Math.max(1, ...rows.map((row) => row.total));
  return (
    <Card className="overflow-hidden">
      <CardHeader title={title} />
      <ul className="divide-y divide-line text-sm">
        {rows.length ? (
          rows.map((row) => (
            <li key={row.label} className="px-4 py-2">
              <div className="flex items-center justify-between gap-3">
                <span className="flex min-w-0 items-center gap-2 text-stone-700">
                  {Icon ? <Icon className="size-3.5 shrink-0 text-stone-400" aria-hidden="true" /> : null}
                  <span className="truncate">{row.label}</span>
                </span>
                <span className="font-semibold tabular text-ink">{formatNumber(row.total)}</span>
              </div>
              <span className="mt-1 block h-1 rounded-full bg-stone-100" aria-hidden="true">
                <span className="block h-full rounded-full bg-stone-400" style={{ width: `${Math.max(4, (row.total / max) * 100)}%` }} />
              </span>
            </li>
          ))
        ) : (
          <li className="px-4 py-3 text-stone-500">—</li>
        )}
      </ul>
    </Card>
  );
}

export default function DeadlineDayPage() {
  const { query, id, update } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<DayData>(id ? `/admin/orders/po-deadlines/${id}` : null, query);
  const carry = useMemo(() => pickFilled(query, DEADLINE_CARRY), [query]);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const day = isoDay(data.day);
  const today = isoDay(data.now);
  const diff = diffDays(today, day);
  const products = asList(data.products);
  const totals = data.totals;
  const short = products.filter((row) => row.stock !== null && row.stock !== undefined && row.remaining > row.stock).length;
  const unknown = products.filter((row) => !row.matched).length;
  const percent = packedPercent(totals.scanned, totals.ordered);
  const dayHref = (target: string, set: Record<string, string> = {}) => `/orders/po-deadlines/detail${search({ id: target, ...set, ...carry })}`;
  const keepPer: Record<string, string> = data.mode === "sku" ? { per: "sku" } : {};

  return (
    <div className="space-y-4">
      <PageHeader
        back={
          <Link href={`/orders/po-deadlines${search({ ...carry, bulan: day.slice(0, 7) })}`} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" aria-hidden="true" /> Tenggat PO
          </Link>
        }
        title={
          <span className="inline-flex flex-wrap items-center gap-2">
            Batas kirim {longDay(day)}
            <Badge tone={diff < 0 ? "danger" : diff === 0 ? "warning" : "neutral"}>{dayLabel(day, today)}</Badge>
          </span>
        }
        summary={`${data.kind === "po" ? "Resi Pre Order" : "Semua resi"} yang belum dikirim dan harus sudah dikirim pada tanggal ini.`}
        actions={
          <>
            <Button asChild variant="secondary">
              <Link href={dayHref(shiftDay(day, -1), keepPer)} title="Tanggal sebelumnya">
                <Icons.chevronLeft /> Sebelumnya
              </Link>
            </Button>
            <Button asChild variant="secondary">
              <Link href={dayHref(shiftDay(day, 1), keepPer)} title="Tanggal berikutnya">
                Berikutnya <Icons.chevronRight />
              </Link>
            </Button>
          </>
        }
      />

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard
          label="Resi"
          value={formatNumber(data.summary.total)}
          hint={data.summary.priority ? `${formatNumber(data.summary.priority)} prioritas` : "Belum dikirim"}
          icon={<Icons.clipboard />}
          tone="brand"
        />
        <StatCard label="Unit harus dikemas" value={formatNumber(totals.remaining)} hint={`${formatNumber(totals.ordered)} unit total · ${percent}% sudah QC`} icon={<Icons.boxes />} />
        <StatCard
          label="Siap dikemas"
          value={formatNumber(data.summary.ready)}
          hint={`${formatNumber(data.summary.waiting)} menunggu stok · ${formatNumber(data.summary.done)} sudah QC`}
          icon={<Icons.circleCheck />}
          tone="success"
        />
        <StatCard
          label="Lewat batas"
          value={formatNumber(data.summary.overdue)}
          hint={data.summary.overdue ? "Jam batas kirimnya sudah lewat" : "Belum ada yang lewat"}
          icon={<Icons.clock />}
          tone={data.summary.overdue > 0 ? "danger" : "neutral"}
        />
      </div>
      <p className="text-xs text-stone-500">
        Siap dikemas: Belum QC dan semua barangnya kebagian stok. Menunggu stok: stok belum cukup atau SKU belum dikenal. Sudah QC: tinggal discan di Serah Terima Paket.
      </p>

      {data.summary.waiting > 0 && short === 0 && unknown === 0 ? (
        <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
          <p className="flex items-center gap-2 font-medium">
            <Icons.info className="size-4" aria-hidden="true" />
            {formatNumber(data.summary.waiting)} resi menunggu stok walaupun stok gudang terlihat cukup.
          </p>
          <p className="mt-0.5 text-xs text-amber-800">
            Stok dibagi dulu ke resi yang lebih mendesak (prioritas dan batas kirim lebih awal). Kerjakan tanggal sebelumnya dulu, atau tambah stok.
          </p>
        </div>
      ) : null}

      {short > 0 || unknown > 0 ? (
        <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
          <p className="flex items-start gap-2 font-medium">
            <Icons.warning className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>
              {short > 0 ? `${formatNumber(short)} barang stoknya kurang dari jumlah yang harus dikemas di tanggal ini. ` : ""}
              {unknown > 0 ? `${formatNumber(unknown)} SKU belum terdaftar di master barang.` : ""}
            </span>
          </p>
          <p className="mt-0.5 text-xs text-amber-800">Stok gudang juga dipakai resi tanggal lain; kekurangan di sini adalah perkiraan bila stok hanya untuk tanggal ini.</p>
        </div>
      ) : null}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <Card className="overflow-hidden lg:col-span-2">
          <CardHeader
            title="Barang yang harus dikemas"
            description={`${formatNumber(products.length)} ${data.mode === "sku" ? "SKU di resi" : "barang di rak"}, sisa terbanyak di atas.`}
            action={
              <div className="inline-flex rounded-md border border-line bg-white p-0.5 text-xs" role="group" aria-label="Ringkas per">
                {[
                  { value: "barang", label: "Per barang", hint: "Paket bundling dipecah jadi isinya: yang diambil dari rak." },
                  { value: "sku", label: "Per SKU resi", hint: "Menurut SKU yang tertulis di resi; paket tetap satu baris." },
                ].map((option) => (
                  <button
                    key={option.value}
                    type="button"
                    title={option.hint}
                    aria-pressed={data.mode === option.value}
                    onClick={() => update({ per: option.value === "barang" ? null : option.value })}
                    className={cn("rounded px-2.5 py-1 transition", data.mode === option.value ? "bg-stone-100 font-medium text-ink" : "text-stone-600 hover:text-ink")}
                  >
                    {option.label}
                  </button>
                ))}
              </div>
            }
          />
          <div className="overflow-x-auto">
            <table className="w-full min-w-[36rem] text-sm">
              <thead className="bg-stone-50 text-xs text-stone-500">
                <tr>
                  <th scope="col" className="px-4 py-2 text-left font-medium">Barang</th>
                  <th scope="col" className="px-3 py-2 text-right font-medium">Resi</th>
                  <th scope="col" className="px-3 py-2 text-right font-medium">Qty</th>
                  <th scope="col" className="px-3 py-2 text-right font-medium" title="Unit yang sudah discan di QC Kemas">
                    Sudah QC
                  </th>
                  <th scope="col" className="px-3 py-2 text-right font-medium" title="Unit yang belum discan di QC Kemas">
                    Sisa
                  </th>
                  <th scope="col" className="px-4 py-2 text-right font-medium" title="Stok barang saat ini di gudang (semua resi ikut memakainya).">
                    Stok gudang
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-line">
                {products.length ? (
                  products.map((row) => {
                    const isShort = row.stock !== null && row.stock !== undefined && row.remaining > row.stock;
                    return (
                      <tr key={`${row.product_id ?? "x"}-${row.sku}`} className="align-top">
                        <td className="px-4 py-2.5">
                          <div className="flex items-start gap-3">
                            {row.image_url ? (
                              <a href={row.image_url} target="_blank" rel="noopener noreferrer" aria-label={`Gambar ${row.name ?? row.sku}`}>
                                <ProductThumb url={row.image_url} name={row.name ?? row.sku} />
                              </a>
                            ) : (
                              <ProductThumb url={null} name={row.name ?? row.sku} />
                            )}
                            <div className="min-w-0">
                              <span className={cn("block font-mono text-[13px]", row.matched ? "text-ink" : "text-amber-700")}>{row.sku}</span>
                              {row.name ? <span className="block text-xs text-stone-500">{row.name}</span> : null}
                              <span className="mt-0.5 flex flex-wrap gap-1">
                                {!row.matched ? <Badge tone="warning">SKU belum terdaftar</Badge> : null}
                                {row.from_bundle ? <Badge tone="purple">Dari paket</Badge> : null}
                              </span>
                            </div>
                          </div>
                        </td>
                        <td className="px-3 py-2.5 text-right tabular text-stone-600">{formatNumber(row.orders)}</td>
                        <td className="px-3 py-2.5 text-right tabular">{formatNumber(row.ordered)}</td>
                        <td className="px-3 py-2.5 text-right tabular text-emerald-700">{row.scanned ? formatNumber(row.scanned) : "—"}</td>
                        <td className={cn("px-3 py-2.5 text-right text-base font-semibold tabular", row.remaining > 0 ? "text-ink" : "text-stone-400")}>{formatNumber(row.remaining)}</td>
                        <td className="px-4 py-2.5 text-right tabular">
                          {row.stock === null || row.stock === undefined ? (
                            <span className="text-stone-400">—</span>
                          ) : (
                            <>
                              <span className={cn("font-medium", isShort ? "text-rose-700" : "text-ink")}>{formatNumber(row.stock)}</span>
                              {isShort ? <span className="block text-[11px] text-rose-700">kurang {formatNumber(row.remaining - Math.max(0, row.stock))}</span> : null}
                            </>
                          )}
                        </td>
                      </tr>
                    );
                  })
                ) : (
                  <tr>
                    <td colSpan={6} className="py-10 text-center text-sm text-stone-500">
                      Tidak ada barang yang harus dikemas di tanggal ini.
                    </td>
                  </tr>
                )}
              </tbody>
              {products.length ? (
                <tfoot>
                  <tr className="bg-stone-50 font-semibold">
                    <td className="px-4 py-2.5">Total</td>
                    <td className="px-3 py-2.5 text-right tabular">{formatNumber(totals.orders)}</td>
                    <td className="px-3 py-2.5 text-right tabular">{formatNumber(totals.ordered)}</td>
                    <td className="px-3 py-2.5 text-right tabular text-emerald-700">{formatNumber(totals.scanned)}</td>
                    <td className="px-3 py-2.5 text-right tabular">{formatNumber(totals.remaining)}</td>
                    <td />
                  </tr>
                </tfoot>
              ) : null}
            </table>
          </div>
        </Card>

        <div className="space-y-4">
          <Breakdown title="Per kurir" rows={asList(data.couriers)} icon={Icons.truck} />
          <Breakdown title="Per toko" rows={asList(data.stores)} icon={Icons.store} />
          <Breakdown
            title="Per lama PO"
            rows={asList(data.leadTimes).map((row) => ({ label: row.po_days === null ? "Belum diketahui" : row.po_days === 0 ? "Siap stok" : `${row.po_days} hari`, total: row.total }))}
          />
        </div>
      </div>

      <Card className="overflow-hidden">
        <div className="border-b border-line px-4 py-3">
          <h2 className="text-base font-semibold text-ink">Resi</h2>
          <p className="mt-0.5 text-xs text-stone-500">{formatNumber(data.orders.meta.total)} resi, urut prioritas lalu jam batas kirim.</p>
        </div>
        <DeadlineOrdersTable orders={data.orders.data} now={data.now} variant="day" emptyText="Tidak ada resi dengan batas kirim di tanggal ini." />
        <Pagination meta={data.orders.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="resi" />
      </Card>
    </div>
  );
}
