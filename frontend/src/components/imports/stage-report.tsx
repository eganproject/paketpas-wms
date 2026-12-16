"use client";

import Link from "next/link";
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { DateRangeValue } from "@/components/orders/types";

export type StageKey = "awaiting" | "checked" | "shipped" | "cancelled";

/** Tahap resi pada laporan Resi per Hari dan Per Ekspedisi. */
export const REPORT_STAGES: Array<{ key: StageKey; label: string; stage: string; tone: string; bg: string; color: string }> = [
  { key: "awaiting", label: "Belum QC", stage: "belum-qc", tone: "text-amber-700", bg: "bg-amber-50", color: "#f59e0b" },
  { key: "checked", label: "Siap", stage: "serah-terima", tone: "text-ink", bg: "bg-stone-100", color: "#57534e" },
  { key: "shipped", label: "Dikirim", stage: "dikirim", tone: "text-emerald-700", bg: "bg-emerald-50", color: "#10b981" },
  { key: "cancelled", label: "Batal", stage: "batal", tone: "text-red-700", bg: "bg-red-50", color: "#ef4444" },
];

export type StageCounts = Record<StageKey, number> & { total: number };

/** Bagian resi yang tidak lagi menunggu packing: lolos QC, dikirim, atau batal. */
export function readiness(row: StageCounts): number {
  return row.total > 0 ? Math.round(((row.checked + row.shipped + row.cancelled) / row.total) * 100) : 100;
}

function dmySlash(date: string) {
  const [y, m, d] = date.slice(0, 10).split("-");
  return `${d}/${m}/${y}`;
}

/** Sama dengan DateRange::label(). */
export function rangeLabel(range: DateRangeValue | null | undefined, isAll: boolean): string {
  const from = range?.from ?? null;
  const to = range?.to ?? null;
  if (isAll || (!from && !to)) return "semua tanggal";
  if (from && from === to) return dmySlash(from);
  if (from && to) return `${dmySlash(from)} – ${dmySlash(to)}`;
  if (from) return `sejak ${dmySlash(from)}`;
  return `sampai ${dmySlash(to as string)}`;
}

/** Tautan ke daftar Pesanan dengan filter yang sama. */
export function ordersHref(params: Record<string, string | null | undefined>): string {
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) if (value) search.set(key, value);
  const query = search.toString();
  return `/orders${query ? `?${query}` : ""}`;
}

export function StageCountLink({ value, stage, href, compact }: { value: number; stage: (typeof REPORT_STAGES)[number]; href: string; compact?: boolean }) {
  if (compact) {
    return (
      <Link href={href} className={cn("block rounded-lg py-2 text-center", value > 0 ? stage.bg : "bg-stone-50/70")}>
        <span className={cn("block text-[11px]", value > 0 ? stage.tone : "text-stone-400")}>{stage.label}</span>
        <span className={cn("block text-sm font-semibold tabular", value > 0 ? stage.tone : "text-stone-300")}>{formatNumber(value)}</span>
      </Link>
    );
  }
  if (value <= 0) return <span className="text-sm text-stone-300">—</span>;
  return (
    <Link
      href={href}
      className={cn("inline-flex rounded-lg px-2 py-1 text-sm font-semibold tabular transition hover:opacity-80", stage.bg, stage.tone)}
      title={`Buka ${formatNumber(value)} resi ${stage.label}`}
    >
      {formatNumber(value)}
    </Link>
  );
}

/**
 * Bilah kesiapan bertumpuk: tiap warna satu tahap, angka di kanan adalah
 * persentase resi yang tidak lagi menunggu packing.
 */
export function ReadinessBar({ row, className, suffix = "" }: { row: StageCounts; className?: string; suffix?: string }) {
  const pct = readiness(row);
  const label = REPORT_STAGES.map((stage) => `${stage.label} ${formatNumber(row[stage.key])}`).join(", ");
  return (
    <div className={cn("flex items-center gap-2", className)} title={label}>
      <div className="flex h-1.5 w-24 shrink-0 overflow-hidden rounded-full bg-stone-100" role="img" aria-label={`Kesiapan ${pct}%: ${label}`}>
        {row.total > 0
          ? REPORT_STAGES.map((stage) =>
              row[stage.key] > 0 ? <span key={stage.key} className="h-full" style={{ flexGrow: row[stage.key], backgroundColor: stage.color }} /> : null,
            )
          : null}
      </div>
      <span className={cn("text-xs tabular", pct === 100 ? "text-emerald-700" : "text-stone-500")}>
        {pct}%{suffix}
      </span>
    </div>
  );
}

export function StageLegend() {
  return (
    <ul className="flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-stone-500" aria-label="Keterangan warna">
      {REPORT_STAGES.map((stage) => (
        <li key={stage.key} className="inline-flex items-center gap-1.5">
          <span className="size-2 rounded-full" style={{ backgroundColor: stage.color }} aria-hidden="true" />
          {stage.label}
        </li>
      ))}
    </ul>
  );
}

/** Grafik batang bertumpuk jumlah resi per tahap untuk tiap label (tanggal / ekspedisi). */
export function StageStackChart({ data, height = 180, caption }: { data: Array<StageCounts & { label: string }>; height?: number; caption: string }) {
  if (!data.length) return null;
  return (
    <figure>
      <div style={{ height }} className="-mx-2" aria-hidden="true">
        <ResponsiveContainer width="100%" height="100%">
          <BarChart data={data} margin={{ top: 8, right: 8, bottom: 0, left: 8 }}>
            <CartesianGrid vertical={false} stroke="#f0efed" strokeDasharray="3 3" />
            <XAxis dataKey="label" tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: "#a8a29e" }} minTickGap={12} />
            <YAxis hide allowDecimals={false} />
            <Tooltip cursor={{ fill: "#fafaf9" }} contentStyle={{ borderRadius: 10, border: "1px solid #e7e5e4", fontSize: 12 }} formatter={(value, name) => [formatNumber(value), name]} />
            {REPORT_STAGES.map((stage, index) => (
              <Bar
                key={stage.key}
                dataKey={stage.key}
                name={stage.label}
                stackId="stage"
                fill={stage.color}
                maxBarSize={28}
                radius={index === REPORT_STAGES.length - 1 ? [4, 4, 0, 0] : undefined}
              />
            ))}
          </BarChart>
        </ResponsiveContainer>
      </div>
      <figcaption className="sr-only">
        {caption}:{" "}
        {data.map((row) => `${row.label} ${formatNumber(row.total)} resi (${REPORT_STAGES.map((s) => `${s.label} ${row[s.key]}`).join(", ")})`).join("; ")}
      </figcaption>
    </figure>
  );
}
