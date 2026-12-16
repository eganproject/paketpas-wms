"use client";

import Link from "next/link";
import { useMemo, useState } from "react";
import { Icons } from "@/components/icons";
import { DeadlineOrdersTable } from "@/components/orders/deadline-orders";
import {
  DEADLINE_BUCKETS,
  DEADLINE_CARRY,
  DEADLINE_KINDS,
  DEADLINE_STAGES,
  dayLabel,
  dayMonthYear,
  isoDay,
  longDay,
  monthYear,
  shiftDay,
  shortDay,
} from "@/components/orders/deadline-utils";
import { PillFilter } from "@/components/orders/pill-filter";
import type { ShipmentOrderRow } from "@/components/orders/types";
import { pickFilled } from "@/components/orders/utils";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface BucketRow {
  key: string;
  label: string;
  total: number;
  ready: number;
  waiting: number;
  done: number;
  priority: number;
}

interface DayRow {
  day: string;
  total: number;
  ready: number;
  waiting: number;
  done: number;
  overdue: number;
}

interface DeadlinesData {
  now: string;
  kind: string;
  stage: string;
  bucket: string;
  date: string | null;
  poDays: number | null | false;
  buckets: Record<string, BucketRow>;
  days: DayRow[];
  leadTimes: Array<{ po_days: number | null; total: number; buckets: Record<string, number> | [] }>;
  orders: Paginated<ShipmentOrderRow>;
  total: number;
  stores: string[];
  couriers: string[];
  view: "kalender" | "daftar";
  month: string;
}

const WEEKDAYS = ["Sen", "Sel", "Rab", "Kam", "Jum", "Sab", "Min"];

function query(params: Record<string, string | null | undefined>): string {
  const search = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => value && search.set(key, value));
  const text = search.toString();
  return text ? `?${text}` : "";
}

function scrollToOrders() {
  window.setTimeout(() => document.getElementById("daftar-resi")?.scrollIntoView({ behavior: "smooth", block: "start" }), 50);
}

function Calendar({
  data,
  today,
  picked,
  onToggle,
  dayHref,
}: {
  data: DeadlinesData;
  today: string;
  picked: string[];
  onToggle: (day: string) => void;
  dayHref: (day: string) => string;
}) {
  const month = isoDay(data.month);
  const monthKey = month.slice(0, 7);
  const byDay = new Map(data.days.map((row) => [isoDay(row.day), row]));
  const firstWeekday = (new Date(`${month}T00:00:00Z`).getUTCDay() + 6) % 7;
  const gridStart = shiftDay(month, -firstWeekday);
  const [y, m] = monthKey.split("-").map(Number);
  const monthEnd = new Date(Date.UTC(y, m, 0)).toISOString().slice(0, 10);
  const endWeekday = (new Date(`${monthEnd}T00:00:00Z`).getUTCDay() + 6) % 7;
  const gridEnd = shiftDay(monthEnd, 6 - endWeekday);
  const cells: string[] = [];
  for (let cursor = gridStart; cursor <= gridEnd; cursor = shiftDay(cursor, 1)) cells.push(cursor);

  const inMonth = data.days.filter((row) => isoDay(row.day).startsWith(monthKey));
  const maxDay = Math.max(1, ...inMonth.map((row) => row.total));
  const before = data.days.filter((row) => isoDay(row.day) < gridStart).reduce((sum, row) => sum + row.total, 0);
  const after = data.days.filter((row) => isoDay(row.day) > gridEnd).reduce((sum, row) => sum + row.total, 0);
  const active = data.date ? isoDay(data.date) : null;

  return (
    <div className="p-3 sm:p-4">
      {before > 0 || after > 0 ? (
        <div className="mb-3 flex flex-wrap gap-2 text-xs">
          {before > 0 ? <span className="rounded-md bg-rose-50 px-2 py-1 text-rose-700">{formatNumber(before)} resi batasnya sebelum kalender ini</span> : null}
          {after > 0 ? <span className="rounded-md bg-stone-100 px-2 py-1 text-stone-600">{formatNumber(after)} resi batasnya setelah kalender ini</span> : null}
        </div>
      ) : null}
      <div className="grid grid-cols-7 gap-1 text-center text-[11px] font-medium uppercase tracking-wide text-stone-500" aria-hidden="true">
        {WEEKDAYS.map((weekday) => (
          <div key={weekday} className="py-1">
            {weekday}
          </div>
        ))}
      </div>
      <ul className="grid grid-cols-7 gap-1" aria-label={`Kalender batas kirim ${monthYear(month)}`}>
        {cells.map((day) => {
          const row = byDay.get(day);
          const count = row?.total ?? 0;
          const past = day < today;
          const isToday = day === today;
          const isActive = active === day;
          const outside = !day.startsWith(monthKey);
          const heat = count > 0 ? Math.ceil((count * 4) / maxDay) : 0;
          const late = past || (row?.overdue ?? 0) > 0;
          const description = row
            ? `${formatNumber(count)} resi: ${formatNumber(row.ready)} siap dikemas, ${formatNumber(row.waiting)} menunggu stok, ${formatNumber(row.done)} sudah QC.${row.overdue > 0 ? ` ${formatNumber(row.overdue)} sudah lewat batas.` : ""}`
            : "";
          const body = (
            <>
              <span className={cn("text-xs", isToday ? "font-semibold text-amber-700" : "text-stone-500")}>
                {Number(day.slice(8))}
                {isToday ? <span className="hidden sm:inline"> · Hari ini</span> : null}
              </span>
              {count > 0 && row ? (
                <>
                  <span className={cn("mt-auto text-lg font-semibold leading-6 tabular sm:text-xl", late ? "text-rose-700" : "text-ink")}>{formatNumber(count)}</span>
                  <span className="hidden truncate text-[10px] text-stone-500 sm:block">
                    {row.ready} siap{row.done ? ` · ${row.done} QC` : ""}
                  </span>
                </>
              ) : null}
            </>
          );
          const cellClass = cn(
            "relative flex min-h-[64px] flex-col rounded-md border p-1.5 text-left transition sm:min-h-[84px] sm:p-2",
            outside && "opacity-50",
            isActive ? "ring-2 ring-brand-500" : isToday ? "border-amber-400" : "border-line",
            count === 0 && "bg-white",
            count > 0 && "hover:border-stone-300",
            count > 0 && late && "bg-rose-50",
            count > 0 && !late && isToday && "bg-amber-50",
            count > 0 && !past && !isToday && !late && (heat <= 2 ? "bg-brand-50" : "bg-brand-100"),
          );
          return (
            <li key={day} className="relative">
              {count > 0 ? (
                <>
                  <input
                    type="checkbox"
                    checked={picked.includes(day)}
                    onChange={() => onToggle(day)}
                    aria-label={`Pilih ${dayMonthYear(day)} untuk rencana produksi`}
                    className="absolute right-1.5 top-1.5 z-10 size-4 rounded accent-brand-500"
                  />
                  <Link href={dayHref(day)} className={cellClass} title={`${longDay(day)} — ${description}`} aria-label={`${longDay(day)}: ${description}`}>
                    {body}
                  </Link>
                </>
              ) : (
                <div className={cellClass} aria-label={longDay(day)}>
                  {body}
                </div>
              )}
            </li>
          );
        })}
      </ul>
      <p className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-stone-500">
        <span className="inline-flex items-center gap-1">
          <span className="size-2.5 rounded-sm bg-rose-100 ring-1 ring-rose-200" aria-hidden="true" /> Lewat batas
        </span>
        <span className="inline-flex items-center gap-1">
          <span className="size-2.5 rounded-sm bg-amber-50 ring-1 ring-amber-400" aria-hidden="true" /> Hari ini
        </span>
        <span className="inline-flex items-center gap-1">
          <span className="size-2.5 rounded-sm bg-brand-100" aria-hidden="true" /> Makin gelap, makin banyak resi
        </span>
      </p>
    </div>
  );
}

function DayList({ data, today, picked, onToggle, dayHref }: { data: DeadlinesData; today: string; picked: string[]; onToggle: (day: string) => void; dayHref: (day: string) => string }) {
  const max = Math.max(1, ...data.days.map((row) => row.total));
  const active = data.date ? isoDay(data.date) : null;
  if (!data.days.length) return <p className="py-8 text-center text-sm text-stone-500">Tidak ada resi yang belum dikirim dengan batas kirim.</p>;
  return (
    <div className="max-h-[420px] overflow-auto">
      <table className="w-full text-sm">
        <thead className="sticky top-0 z-10 bg-stone-50 text-xs text-stone-500">
          <tr>
            <th scope="col" className="w-8 px-3 py-2">
              <span className="sr-only">Pilih</span>
            </th>
            <th scope="col" className="px-3 py-2 text-left font-medium">Batas kirim</th>
            <th scope="col" className="px-3 py-2 text-right font-medium">Resi</th>
            <th scope="col" className="px-3 py-2 text-right font-medium" title="Belum QC dan semua barangnya kebagian stok.">
              Siap dikemas
            </th>
            <th scope="col" className="px-3 py-2 text-right font-medium" title="Belum QC, stok belum cukup atau SKU belum dikenal.">
              Menunggu stok
            </th>
            <th scope="col" className="px-3 py-2 text-right font-medium" title="Sudah lolos QC Kemas, tinggal discan di Serah Terima Paket.">
              Sudah QC
            </th>
            <th scope="col" className="hidden w-40 px-3 py-2 sm:table-cell">
              <span className="sr-only">Proporsi</span>
            </th>
          </tr>
        </thead>
        <tbody className="divide-y divide-line">
          {data.days.map((row) => {
            const day = isoDay(row.day);
            const past = day < today;
            const isToday = day === today;
            const isActive = active === day;
            const width = Math.round((row.total * 100) / max);
            return (
              <tr key={day} className={cn(isActive ? "bg-brand-50" : (past || row.overdue > 0) && "bg-rose-50/40")}>
                <td className="px-3 py-2">
                  <input type="checkbox" checked={picked.includes(day)} onChange={() => onToggle(day)} className="size-4 rounded accent-brand-500" aria-label={`Pilih ${dayMonthYear(day)} untuk rencana produksi`} />
                </td>
                <td className="px-3 py-2">
                  <Link href={dayHref(day)} className="block hover:underline">
                    <span className="font-medium text-ink">{shortDay(day)}</span>
                    <span
                      className={cn(
                        "ml-1 text-xs",
                        past || row.overdue > 0 ? "font-medium text-rose-700" : isToday ? "font-medium text-amber-700" : "text-stone-500",
                      )}
                    >
                      {dayLabel(day, today)}
                    </span>
                  </Link>
                  {row.overdue > 0 && !past ? <p className="text-[11px] text-rose-700">{formatNumber(row.overdue)} sudah lewat jamnya</p> : null}
                </td>
                <td className="px-3 py-2 text-right font-semibold tabular text-ink">{formatNumber(row.total)}</td>
                <td className="px-3 py-2 text-right tabular">{row.ready ? formatNumber(row.ready) : "—"}</td>
                <td className="px-3 py-2 text-right tabular">{row.waiting ? formatNumber(row.waiting) : "—"}</td>
                <td className="px-3 py-2 text-right tabular">{row.done ? formatNumber(row.done) : "—"}</td>
                <td className="hidden px-3 py-2 sm:table-cell">
                  <div className="h-1.5 w-full rounded-full bg-stone-100" aria-hidden="true">
                    <div className={cn("h-1.5 rounded-full", past ? "bg-rose-500" : isToday ? "bg-amber-500" : "bg-brand-500")} style={{ width: `${width}%` }} />
                  </div>
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

export default function PoDeadlinesPage() {
  const { query: current, get, update } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<DeadlinesData>("/admin/orders/po-deadlines", current);
  const [picked, setPicked] = useState<string[]>([]);
  const carry = useMemo(() => pickFilled(current, DEADLINE_CARRY), [current]);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const today = isoDay(data.now);
  const buckets = DEADLINE_BUCKETS.map((meta) => ({ ...meta, ...(data.buckets[meta.key] ?? { total: 0, ready: 0, waiting: 0, done: 0, priority: 0 }) }));
  const dayHref = (day: string) => `/orders/po-deadlines/detail${query({ id: day, ...carry })}`;
  const productionHref = (extra: Record<string, string>) => `/orders/po-deadlines/produksi${query({ ...carry, ...extra })}`;
  // Memilih kelompok, tanggal, atau lama PO saling menggantikan.
  const pick = (set: Record<string, string | null>) => {
    update({ kelompok: null, tanggal: null, lama: null, ...set });
    scrollToOrders();
  };
  const toggleDay = (day: string) => setPicked((list) => (list.includes(day) ? list.filter((d) => d !== day) : [...list, day]));

  const activeLabel =
    data.bucket !== ""
      ? (DEADLINE_BUCKETS.find((b) => b.key === data.bucket)?.label ?? null)
      : data.date
        ? `Batas kirim ${longDay(isoDay(data.date))}`
        : data.poDays !== false
          ? data.poDays === null
            ? "Lama PO belum diketahui"
            : `Lama PO ${data.poDays} hari`
          : null;

  const month = isoDay(data.month);
  const monthKey = month.slice(0, 7);
  const showStoreCourier = data.stores.length > 1 || data.couriers.length > 1 || !!get("store") || !!get("courier");

  return (
    <div className="space-y-4 pb-20 lg:pb-0">
      <PageHeader
        title="Tenggat PO"
        summary="Berapa resi yang masih harus diproses, dikelompokkan menurut batas kirimnya. Kerjakan dari yang paling kiri."
        actions={
          <>
            <Button asChild variant="primary">
              <Link href={productionHref({ dari: today, sampai: shiftDay(today, 6) })} title="Kebutuhan barang dan yang harus diproduksi untuk tanggal batas kirim tertentu">
                <Icons.chart /> Rencana Produksi
              </Link>
            </Button>
            <Button asChild variant="secondary">
              <Link href="/orders/packing-list">
                <Icons.list /> Packing List Harian
              </Link>
            </Button>
            <Button asChild variant="secondary">
              <Link href="/po-periods">
                <Icons.calendar /> Lama PO
              </Link>
            </Button>
          </>
        }
      />

      <Card className="space-y-2 px-3 py-3 text-sm sm:px-4">
        <PillFilter
          label="Jenis"
          showAll={false}
          value={data.kind}
          onChange={(value) => update({ jenis: value === "po" ? null : value })}
          options={DEADLINE_KINDS}
        />
        <PillFilter label="Tahap" showAll={false} value={data.stage} onChange={(tahap) => update({ tahap })} options={DEADLINE_STAGES} />
        {showStoreCourier ? (
          <div className="flex flex-col gap-1.5 sm:flex-row sm:items-center">
            <span className="w-24 shrink-0 text-xs text-stone-500">Toko / kurir</span>
            <div className="flex flex-wrap gap-2">
              <Select aria-label="Toko" value={get("store")} onChange={(event) => update({ store: event.target.value })} placeholder="Semua toko" options={data.stores.map((value) => ({ value, label: value }))} className="w-auto min-w-40" />
              <Select aria-label="Kurir" value={get("courier")} onChange={(event) => update({ courier: event.target.value })} placeholder="Semua kurir" options={data.couriers.map((value) => ({ value, label: value }))} className="w-auto min-w-40" />
            </div>
          </div>
        ) : null}
      </Card>

      <ul className="grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-7" aria-label="Jumlah resi per kelompok batas kirim">
        {buckets.map((row) => {
          const active = data.bucket === row.key;
          const urgent = row.total > 0 && (row.key === "overdue" || row.key === "today");
          return (
            <li key={row.key}>
              <button
                type="button"
                onClick={() => pick(active ? {} : { kelompok: row.key })}
                aria-pressed={active}
                title={`${row.label}: ${row.hint}`}
                className={cn(
                  "relative block w-full min-w-0 overflow-hidden rounded-[var(--radius-card)] border border-line bg-white px-4 pb-3 pt-4 text-left transition-colors hover:border-stone-300 hover:bg-stone-50",
                  active && "ring-2 ring-brand-500",
                )}
              >
                <span className={cn("absolute inset-x-0 top-0 h-1", row.bar)} aria-hidden="true" />
                <span className="block truncate text-sm text-stone-500">{row.label}</span>
                <span className={cn("mt-1 block text-2xl font-semibold sm:text-[26px] sm:leading-8", urgent ? row.text : "text-ink")}>{formatNumber(row.total)}</span>
                <span className="mt-0.5 block truncate text-xs text-stone-500" title="Siap dikemas · menunggu stok · sudah QC">
                  {row.total > 0 ? `${formatNumber(row.ready)} siap · ${formatNumber(row.waiting)} tunggu${row.done ? ` · ${formatNumber(row.done)} QC` : ""}` : "resi"}
                </span>
              </button>
            </li>
          );
        })}
      </ul>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <Card className="overflow-hidden lg:col-span-2">
          <CardHeader
            title={data.view === "kalender" ? "Kalender batas kirim" : "Per tanggal batas kirim"}
            description={`${formatNumber(data.total)} resi ${data.kind === "po" ? "PO " : ""}belum dikirim. Klik tanggal untuk rinciannya, atau centang beberapa tanggal untuk rencana produksi.`}
            action={
              <div className="flex flex-wrap items-center gap-2">
                {data.view === "kalender" ? (
                  <div className="flex items-center gap-1">
                    <Button variant="ghost" size="icon-sm" aria-label="Bulan sebelumnya" title="Bulan sebelumnya" onClick={() => update({ bulan: shiftDay(month, -1).slice(0, 7) })}>
                      <Icons.chevronLeft />
                    </Button>
                    <span className="min-w-28 text-center text-sm font-medium text-ink" aria-live="polite">
                      {monthYear(month)}
                    </span>
                    <Button
                      variant="ghost"
                      size="icon-sm"
                      aria-label="Bulan berikutnya"
                      title="Bulan berikutnya"
                      onClick={() => {
                        const [y, m] = monthKey.split("-").map(Number);
                        update({ bulan: new Date(Date.UTC(y, m, 1)).toISOString().slice(0, 7) });
                      }}
                    >
                      <Icons.chevronRight />
                    </Button>
                    {monthKey !== today.slice(0, 7) ? (
                      <Button variant="secondary" size="sm" onClick={() => update({ bulan: null })}>
                        Bulan ini
                      </Button>
                    ) : null}
                  </div>
                ) : null}
                <div className="inline-flex rounded-md border border-line bg-white p-0.5 text-xs" role="group" aria-label="Tampilan">
                  {(["kalender", "daftar"] as const).map((value) => (
                    <button
                      key={value}
                      type="button"
                      aria-pressed={data.view === value}
                      onClick={() => update({ tampilan: value === "kalender" ? null : value })}
                      className={cn("inline-flex items-center gap-1 rounded px-2.5 py-1 transition", data.view === value ? "bg-stone-100 font-medium text-ink" : "text-stone-600 hover:text-ink")}
                    >
                      {value === "kalender" ? <Icons.calendarDays className="size-3.5" aria-hidden="true" /> : <Icons.list className="size-3.5" aria-hidden="true" />}
                      {value === "kalender" ? "Kalender" : "Daftar"}
                    </button>
                  ))}
                </div>
              </div>
            }
          />
          {data.view === "kalender" ? (
            <Calendar data={data} today={today} picked={picked} onToggle={toggleDay} dayHref={dayHref} />
          ) : (
            <DayList data={data} today={today} picked={picked} onToggle={toggleDay} dayHref={dayHref} />
          )}
        </Card>

        <Card className="overflow-hidden">
          <CardHeader title="Per lama PO" description="Lead time produk saat pesanan dibayar." />
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-stone-50 text-xs text-stone-500">
                <tr>
                  <th scope="col" className="px-4 py-2 text-left font-medium">Lama PO</th>
                  <th scope="col" className="px-4 py-2 text-right font-medium">Resi</th>
                  <th scope="col" className="px-4 py-2 text-right font-medium" title="Lewat batas">
                    Lewat
                  </th>
                  <th scope="col" className="px-4 py-2 text-right font-medium" title="Hari ini + besok">
                    ≤ Besok
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-line">
                {data.leadTimes.length ? (
                  data.leadTimes.map((row) => {
                    const counts = Array.isArray(row.buckets) ? {} : row.buckets;
                    const isActive = data.poDays !== false && data.poDays === row.po_days;
                    const late = counts.overdue ?? 0;
                    const near = (counts.today ?? 0) + (counts.tomorrow ?? 0);
                    return (
                      <tr key={row.po_days ?? "x"} className={cn(isActive && "bg-brand-50")}>
                        <td className="px-4 py-2">
                          <button
                            type="button"
                            className="text-left hover:underline"
                            aria-pressed={isActive}
                            onClick={() => pick(isActive ? {} : { lama: row.po_days === null ? "x" : String(row.po_days) })}
                          >
                            {row.po_days === null ? <span className="text-stone-500">Belum diketahui</span> : row.po_days === 0 ? "Siap stok" : `${row.po_days} hari`}
                          </button>
                        </td>
                        <td className="px-4 py-2 text-right font-semibold tabular text-ink">{formatNumber(row.total)}</td>
                        <td className={cn("px-4 py-2 text-right tabular", late > 0 && "font-medium text-rose-700")}>{late ? formatNumber(late) : "—"}</td>
                        <td className={cn("px-4 py-2 text-right tabular", near > 0 && "font-medium text-amber-700")}>{near ? formatNumber(near) : "—"}</td>
                      </tr>
                    );
                  })
                ) : (
                  <tr>
                    <td colSpan={4} className="py-8 text-center text-sm text-stone-500">
                      Belum ada resi.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </Card>
      </div>

      {picked.length ? (
        <div
          className="fixed inset-x-3 bottom-20 z-40 mx-auto flex max-w-xl items-center justify-between gap-3 rounded-xl bg-ink px-4 py-3 text-sm text-white shadow-lg lg:bottom-6"
          role="region"
          aria-label="Rencana produksi"
        >
          <span aria-live="polite">
            <strong>{picked.length}</strong> tanggal dipilih
          </span>
          <div className="flex items-center gap-2">
            <button type="button" className="rounded-md px-2 py-1 text-xs text-stone-300 hover:text-white" onClick={() => setPicked([])}>
              Batal
            </button>
            <Link
              href={productionHref({ tanggal: [...picked].sort().join(",") })}
              className="inline-flex items-center gap-1.5 rounded-md bg-brand-500 px-3 py-1.5 text-xs font-semibold text-ink hover:bg-brand-400"
            >
              <Icons.chart className="size-3.5" aria-hidden="true" /> Lihat rencana produksi
            </Link>
          </div>
        </div>
      ) : null}

      <Card id="daftar-resi" className="scroll-mt-16 overflow-hidden">
        <div className="border-b border-line px-4 py-3">
          <h2 className="text-base font-semibold text-ink">Resi {activeLabel ? `· ${activeLabel}` : "paling mendesak"}</h2>
          <p className="mt-0.5 text-xs text-stone-500">
            {formatNumber(data.orders.meta.total)} resi, urut prioritas lalu batas kirim terdekat.{" "}
            {activeLabel ? (
              <button type="button" className="font-medium text-brand-700 hover:underline" onClick={() => pick({})}>
                Tampilkan semua
              </button>
            ) : null}
          </p>
        </div>
        <DeadlineOrdersTable orders={data.orders.data} now={data.now} variant="index" loading={isFetching && !data} emptyText="Tidak ada resi di kelompok ini." />
        <Pagination meta={data.orders.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="resi" />
      </Card>
    </div>
  );
}
