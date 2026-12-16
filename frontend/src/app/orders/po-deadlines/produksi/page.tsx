"use client";

import Link from "next/link";
import { useEffect, useMemo, useState, type FormEvent } from "react";
import { ProductThumb } from "@/components/domain/product";
import { Icons } from "@/components/icons";
import { DEADLINE_CARRY, isoDay, shiftDay } from "@/components/orders/deadline-utils";
import { pickFilled } from "@/components/orders/utils";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

type DayMap = Record<string, number> | [];

interface PlanRow {
  product_id: number | null;
  sku: string;
  name: string | null;
  image_url: string | null;
  matched: boolean;
  from_bundle: boolean;
  days: DayMap;
  short_days: DayMap;
  needed: number;
  stock: number | null;
  available: number;
  earlier: number;
  covered: number;
  short: number;
}

interface ProductionData {
  plan: {
    dates: string[];
    rows: PlanRow[] | Record<string, PlanRow>;
    totals: { orders: number; products: number; needed: number; covered: number; short: number; short_products: number; earlier_short: number; unmatched: number };
  };
  kind: string;
  stage: string;
  mode: "barang" | "sku";
  description: string;
  now: string;
}

const fmt = (options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat("id-ID", { ...options, timeZone: "UTC" });
const CHIP = fmt({ weekday: "short", day: "2-digit", month: "short" });
const COLUMN = fmt({ day: "2-digit", month: "short" });
const utc = (day: string) => new Date(`${day}T00:00:00Z`);

function at(map: DayMap, key: string): number {
  return Array.isArray(map) ? 0 : (map[key] ?? 0);
}

function span(from: string, days: number): string[] {
  return Array.from({ length: days }, (_, index) => shiftDay(from, index));
}

export default function DeadlineProductionPage() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<ProductionData>("/admin/orders/po-deadlines/produksi", query);
  const carry = useMemo(() => pickFilled(query, DEADLINE_CARRY), [query]);
  const keys = useMemo(() => (data?.plan.dates ?? []).map(isoDay), [data]);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");

  useEffect(() => {
    setFrom(keys[0] ?? "");
    setTo(keys[keys.length - 1] ?? "");
  }, [keys]);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const plan = data.plan;
  const rows = Array.isArray(plan.rows) ? plan.rows : Object.values(plan.rows);
  const totals = plan.totals;
  const showDays = keys.length <= 10;
  const today = isoDay(data.now);
  const pickDates = (list: string[], set: Record<string, string | null> = {}) => update({ tanggal: list.length ? list.join(",") : null, dari: null, sampai: null, ...set });

  const [y, m] = today.split("-").map(Number);
  const monthEnd = new Date(Date.UTC(y, m, 0)).toISOString().slice(0, 10);
  const nextMonthStart = new Date(Date.UTC(y, m, 1)).toISOString().slice(0, 10);
  const nextMonthDays = new Date(Date.UTC(y, m + 1, 0)).getUTCDate();
  const quick: Array<[string, string[]]> = [
    ["Hari ini s/d 7 hari", span(today, 7)],
    ["14 hari ke depan", span(today, 14)],
    ["Sisa bulan ini", span(today, Math.round((utc(monthEnd).getTime() - utc(today).getTime()) / 86_400_000) + 1)],
    ["Bulan depan", span(nextMonthStart, nextMonthDays)],
  ];

  const exportQuery = { ...carry, ...(get("per") ? { per: get("per") } : {}), tanggal: keys.join(",") };
  const applyRange = (event: FormEvent) => {
    event.preventDefault();
    if (!from || !to) return;
    update({ dari: from, sampai: to, tanggal: null });
  };

  return (
    <div className="space-y-4">
      <PageHeader
        back={
          <Link href={`/orders/po-deadlines${Object.keys(carry).length ? `?${new URLSearchParams(carry).toString()}` : ""}`} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" aria-hidden="true" /> Tenggat PO
          </Link>
        }
        title="Rencana Produksi PO"
        summary="Berapa unit tiap barang yang dibutuhkan untuk tanggal batas kirim yang dipilih, dan berapa yang harus diproduksi karena stok tidak cukup."
        actions={
          keys.length ? (
            <>
              <Button asChild variant="secondary">
                <a href={buildUrl("/admin/orders/po-deadlines/produksi/excel", exportQuery)} download>
                  <Icons.spreadsheet /> Unduh Excel
                </a>
              </Button>
              <Button asChild variant="secondary">
                <a href={buildUrl("/admin/orders/po-deadlines/produksi/pdf", exportQuery)} download>
                  <Icons.download /> Unduh PDF
                </a>
              </Button>
            </>
          ) : null
        }
      />

      <Card className="space-y-3 px-3 py-3 text-sm sm:px-4">
        <div className="flex flex-col gap-1.5 sm:flex-row sm:items-start">
          <span className="w-24 shrink-0 pt-1 text-xs text-stone-500">Tanggal dipilih</span>
          <div className="flex flex-wrap gap-1.5">
            {keys.length ? (
              keys.map((key) => (
                <button
                  key={key}
                  type="button"
                  onClick={() => pickDates(keys.filter((k) => k !== key))}
                  title="Hapus tanggal ini"
                  aria-label={`Hapus ${CHIP.format(utc(key))}`}
                  className="inline-flex items-center gap-1 rounded-md border border-brand-500 bg-brand-50 px-2 py-1 text-xs font-medium text-brand-800 hover:bg-brand-100"
                >
                  {CHIP.format(utc(key))} <Icons.close className="size-3" aria-hidden="true" />
                </button>
              ))
            ) : (
              <span className="pt-1 text-stone-500">Belum ada. Centang tanggal di kalender Tenggat PO, atau pilih di bawah.</span>
            )}
          </div>
        </div>
        <div className="flex flex-col gap-1.5 sm:flex-row sm:items-center">
          <span className="w-24 shrink-0 text-xs text-stone-500">Pilih cepat</span>
          <div className="flex flex-wrap gap-1.5">
            {quick.map(([label, list]) => (
              <button
                key={label}
                type="button"
                onClick={() => pickDates(list)}
                className="inline-flex items-center rounded-md border border-line bg-white px-2.5 py-1 text-xs text-stone-600 hover:border-stone-300 hover:text-ink"
              >
                {label}
              </button>
            ))}
          </div>
        </div>
        <form onSubmit={applyRange} className="flex flex-col gap-1.5 sm:flex-row sm:items-center">
          <span className="w-24 shrink-0 text-xs text-stone-500">Rentang</span>
          <div className="flex flex-wrap items-center gap-2">
            <Input type="date" value={from} onChange={(event) => setFrom(event.target.value)} aria-label="Dari tanggal" required className="w-auto" />
            <span className="text-stone-500">s/d</span>
            <Input type="date" value={to} onChange={(event) => setTo(event.target.value)} aria-label="Sampai tanggal" required className="w-auto" />
            <Button type="submit" variant="secondary">
              Terapkan
            </Button>
          </div>
        </form>
        {data.description ? <p className="text-xs text-stone-500">{data.description}</p> : null}
      </Card>

      {keys.length ? (
        <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard label="Resi" value={formatNumber(totals.orders)} hint={`${keys.length} tanggal batas kirim`} icon={<Icons.clipboard />} tone="brand" />
            <StatCard label="Total dibutuhkan" value={formatNumber(totals.needed)} hint={`${formatNumber(totals.products)} barang`} icon={<Icons.boxes />} />
            <StatCard label="Tertutup stok" value={formatNumber(totals.covered)} hint="Bisa dikirim dari stok gudang" icon={<Icons.circleCheck />} tone="success" />
            <StatCard
              label="Harus diproduksi"
              value={formatNumber(totals.short)}
              hint={totals.short_products ? `${formatNumber(totals.short_products)} barang kurang` : "Stok cukup semua"}
              icon={<Icons.warning />}
              tone={totals.short > 0 ? "danger" : "neutral"}
            />
          </div>
          {totals.needed > 0 ? (
            <div aria-label={`Tertutup stok ${formatNumber(totals.covered)} dari ${formatNumber(totals.needed)} unit`} role="img" className="flex h-2 overflow-hidden rounded-full bg-stone-100">
              <span className="h-full bg-emerald-500" style={{ flexGrow: totals.covered }} />
              <span className="h-full bg-rose-500" style={{ flexGrow: totals.short }} />
            </div>
          ) : null}
          <p className="text-xs text-stone-500">Harus diproduksi: kebutuhan tanggal terpilih dikurangi stok gudang yang tersisa setelah dipakai resi yang batas kirimnya lebih awal.</p>

          {totals.earlier_short > 0 ? (
            <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
              <p className="flex items-center gap-2 font-medium">
                <Icons.warning className="size-4" aria-hidden="true" /> Tanggal lain yang lebih awal (tidak dipilih) juga kekurangan {formatNumber(totals.earlier_short)} unit.
              </p>
              <p className="mt-0.5 text-xs text-amber-800">Resi itu memakai stok lebih dulu. Sertakan tanggalnya bila produksinya ikut direncanakan sekarang.</p>
            </div>
          ) : null}

          <Card className="overflow-hidden">
            <CardHeader
              title="Kebutuhan per barang"
              description={`Yang harus diproduksi paling banyak di atas.${showDays ? "" : " Rincian per tanggal ada di Excel."}`}
              action={
                <div className="inline-flex rounded-md border border-line bg-white p-0.5 text-xs" role="group" aria-label="Ringkas per">
                  {[
                    { value: "barang", label: "Per barang" },
                    { value: "sku", label: "Per SKU resi" },
                  ].map((option) => (
                    <button
                      key={option.value}
                      type="button"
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
              <table className="w-full min-w-[40rem] text-sm">
                <thead className="bg-stone-50 text-xs text-stone-500">
                  <tr>
                    <th scope="col" className="px-4 py-2 text-left font-medium">Barang</th>
                    {showDays
                      ? keys.map((key) => (
                          <th key={key} scope="col" className="whitespace-nowrap px-3 py-2 text-right font-medium">
                            {COLUMN.format(utc(key))}
                          </th>
                        ))
                      : null}
                    <th scope="col" className="px-3 py-2 text-right font-medium">Total</th>
                    <th scope="col" className="px-3 py-2 text-right font-medium" title="Stok gudang saat ini, dikurangi yang sudah discan di QC Kemas tetapi belum diserahkan ke kurir.">
                      Stok
                    </th>
                    <th scope="col" className="px-3 py-2 text-right font-medium" title="Dibutuhkan resi di tanggal batas kirim lain yang lebih awal (tidak dipilih). Resi itu memakai stok lebih dulu.">
                      Tgl lain
                    </th>
                    <th scope="col" className="px-3 py-2 text-right font-medium">Tertutup stok</th>
                    <th scope="col" className="px-4 py-2 text-right font-medium">Harus diproduksi</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-line">
                  {rows.length ? (
                    rows.map((row) => (
                      <tr key={`${row.product_id ?? "x"}-${row.sku}`} className="align-top">
                        <td className="px-4 py-2.5">
                          <div className="flex items-start gap-3">
                            <ProductThumb url={row.image_url} name={row.name ?? row.sku} />
                            <div className="min-w-0">
                              <span className={cn("block font-mono text-[13px]", row.matched ? "text-ink" : "text-amber-700")}>{row.sku}</span>
                              {row.name ? <span className="block text-xs text-stone-500">{row.name}</span> : null}
                              <span className="mt-0.5 flex flex-wrap gap-1">
                                {!row.matched ? <Badge tone="warning">SKU belum terdaftar</Badge> : null}
                                {row.from_bundle ? <Badge tone="purple">Termasuk isi paket</Badge> : null}
                              </span>
                            </div>
                          </div>
                        </td>
                        {showDays
                          ? keys.map((key) => {
                              const value = at(row.days, key);
                              const shortage = at(row.short_days, key);
                              return (
                                <td key={key} className="px-3 py-2.5 text-right tabular">
                                  {value ? (
                                    <>
                                      {formatNumber(value)}
                                      {shortage ? <span className="block text-[11px] text-rose-700">−{formatNumber(shortage)}</span> : null}
                                    </>
                                  ) : (
                                    <span className="text-stone-300">—</span>
                                  )}
                                </td>
                              );
                            })
                          : null}
                        <td className="px-3 py-2.5 text-right font-semibold tabular text-ink">{formatNumber(row.needed)}</td>
                        <td className="px-3 py-2.5 text-right tabular">{row.stock === null ? "—" : formatNumber(row.available)}</td>
                        <td className="px-3 py-2.5 text-right tabular text-stone-600">{row.earlier ? formatNumber(row.earlier) : "—"}</td>
                        <td className="px-3 py-2.5 text-right tabular text-emerald-700">{row.covered ? formatNumber(row.covered) : "—"}</td>
                        <td className={cn("px-4 py-2.5 text-right text-base font-semibold tabular", row.short > 0 ? "text-rose-700" : "text-stone-400")}>{formatNumber(row.short)}</td>
                      </tr>
                    ))
                  ) : (
                    <tr>
                      <td colSpan={6 + (showDays ? keys.length : 0)} className="py-10 text-center text-sm text-stone-500">
                        Tidak ada resi yang belum dikirim di tanggal yang dipilih.
                      </td>
                    </tr>
                  )}
                </tbody>
                {rows.length ? (
                  <tfoot>
                    <tr className="bg-stone-50 font-semibold">
                      <td className="px-4 py-2.5">Total</td>
                      {showDays
                        ? keys.map((key) => (
                            <td key={key} className="px-3 py-2.5 text-right tabular">
                              {formatNumber(rows.reduce((sum, row) => sum + at(row.days, key), 0))}
                            </td>
                          ))
                        : null}
                      <td className="px-3 py-2.5 text-right tabular">{formatNumber(totals.needed)}</td>
                      <td />
                      <td className="px-3 py-2.5 text-right tabular">{formatNumber(rows.reduce((sum, row) => sum + row.earlier, 0))}</td>
                      <td className="px-3 py-2.5 text-right tabular text-emerald-700">{formatNumber(totals.covered)}</td>
                      <td className="px-4 py-2.5 text-right tabular text-rose-700">{formatNumber(totals.short)}</td>
                    </tr>
                  </tfoot>
                ) : null}
              </table>
            </div>
          </Card>
          <p className="text-xs text-stone-500">Hanya resi yang belum dikirim dan sudah punya batas kirim. Angka merah kecil di kolom tanggal = kekurangan untuk tanggal itu.</p>
        </>
      ) : null}
    </div>
  );
}
