"use client";

import { useId } from "react";
import { Area, AreaChart, Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

/** Grafik garis mini di dalam tabel (penjualan 14 hari). */
export function Sparkline({
  values,
  width = 96,
  height = 28,
  tone = "auto",
  label,
}: {
  values: number[];
  width?: number;
  height?: number;
  tone?: "auto" | "up" | "down" | "flat";
  label?: string;
}) {
  if (!values.length) return <span className="text-xs text-stone-400">-</span>;
  const max = Math.max(...values);
  const min = Math.min(...values);
  const span = max - min || 1;
  const step = values.length > 1 ? width / (values.length - 1) : width;
  const points = values.map((v, i) => `${(i * step).toFixed(1)},${(height - 3 - ((v - min) / span) * (height - 6)).toFixed(1)}`).join(" ");
  const half = Math.floor(values.length / 2);
  const firstHalf = values.slice(0, half).reduce((a, b) => a + b, 0);
  const secondHalf = values.slice(half).reduce((a, b) => a + b, 0);
  const resolved = tone === "auto" ? (max === 0 ? "flat" : secondHalf >= firstHalf ? "up" : "down") : tone;
  const color = { up: "#16a34a", down: "#dc2626", flat: "#a8a29e" }[resolved];

  return (
    <svg width={width} height={height} viewBox={`0 0 ${width} ${height}`} role="img" aria-label={label ?? `Tren: ${values.join(", ")}`} className="overflow-visible">
      <polyline points={points} fill="none" stroke={color} strokeWidth={1.6} strokeLinejoin="round" strokeLinecap="round" />
    </svg>
  );
}

export interface StockSegment {
  label: string;
  value: number;
  color?: string;
}

const SEGMENT_COLORS = ["#d97706", "#2563eb", "#16a34a", "#8b5cf6", "#0891b2", "#db2777"];

/** Batang stok bertumpuk (gaya nomor 5). Satu segmen = satu gudang/status. */
export function StockBar({ segments, total, low, className }: { segments: StockSegment[]; total?: number; low?: boolean; className?: string }) {
  const sum = segments.reduce((a, s) => a + Math.max(0, s.value), 0);
  const shown = total ?? sum;
  return (
    <div className={cn("flex items-center gap-3", className)}>
      <div className="flex h-2 w-24 shrink-0 gap-0.5 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
        {sum > 0
          ? segments.map((segment, i) =>
              segment.value > 0 ? (
                <span key={i} style={{ flexGrow: segment.value, backgroundColor: segment.color ?? SEGMENT_COLORS[i % SEGMENT_COLORS.length] }} className="h-full rounded-full" />
              ) : null,
            )
          : null}
      </div>
      <span className={cn("tabular text-sm font-medium", low ? "text-red-600" : "text-ink")}>{formatNumber(shown)}</span>
    </div>
  );
}

/** Bar horizontal untuk satu nilai terhadap maksimum (stok per gudang di sheet). */
export function MeterRow({ label, value, max, color = "#f59e0b", suffix = "", danger }: { label: string; value: number; max: number; color?: string; suffix?: string; danger?: boolean }) {
  const pct = max > 0 ? Math.max(2, Math.min(100, (value / max) * 100)) : 0;
  return (
    <div className="grid grid-cols-[minmax(0,8rem)_1fr_auto] items-center gap-3 text-sm">
      <span className="flex min-w-0 items-center gap-2 truncate">
        <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: color }} aria-hidden="true" />
        <span className="truncate">{label}</span>
      </span>
      <span className="h-1.5 rounded-full bg-stone-100" aria-hidden="true">
        <span className="block h-full rounded-full" style={{ width: `${pct}%`, backgroundColor: color }} />
      </span>
      <span className={cn("tabular text-right", danger && "text-red-600")}>
        {formatNumber(value)}
        {suffix}
      </span>
    </div>
  );
}

export interface SeriesPoint {
  label: string;
  value: number;
  [key: string]: string | number;
}

/** Grafik area (penjualan 30 hari) dengan warna merek. */
export function AreaTrend({ data, height = 160, valueLabel = "Jumlah", formatter = formatNumber }: { data: SeriesPoint[]; height?: number; valueLabel?: string; formatter?: (v: unknown) => string }) {
  const id = useId().replace(/:/g, "");
  if (!data.length) return <p className="py-8 text-center text-sm text-stone-400">Belum ada data.</p>;
  return (
    <div style={{ height }} className="-mx-2">
      <ResponsiveContainer width="100%" height="100%">
        <AreaChart data={data} margin={{ top: 8, right: 8, bottom: 0, left: 8 }}>
          <defs>
            <linearGradient id={`fill-${id}`} x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stopColor="#f59e0b" stopOpacity={0.25} />
              <stop offset="100%" stopColor="#f59e0b" stopOpacity={0} />
            </linearGradient>
          </defs>
          <CartesianGrid vertical={false} stroke="#f0efed" strokeDasharray="3 3" />
          <XAxis dataKey="label" tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: "#a8a29e" }} minTickGap={24} />
          <YAxis hide domain={[0, "auto"]} />
          <Tooltip
            cursor={{ stroke: "#d6d3d1" }}
            contentStyle={{ borderRadius: 10, border: "1px solid #e7e5e4", fontSize: 12, boxShadow: "0 6px 20px rgba(0,0,0,.08)" }}
            formatter={(value) => [formatter(value), valueLabel]}
          />
          <Area type="monotone" dataKey="value" stroke="#f59e0b" strokeWidth={2} fill={`url(#fill-${id})`} />
        </AreaChart>
      </ResponsiveContainer>
    </div>
  );
}

export function Bars({ data, height = 200, valueLabel = "Jumlah", color = "#111827", formatter = formatNumber }: { data: SeriesPoint[]; height?: number; valueLabel?: string; color?: string; formatter?: (v: unknown) => string }) {
  if (!data.length) return <p className="py-8 text-center text-sm text-stone-400">Belum ada data.</p>;
  return (
    <div style={{ height }} className="-mx-2">
      <ResponsiveContainer width="100%" height="100%">
        <BarChart data={data} margin={{ top: 8, right: 8, bottom: 0, left: 8 }}>
          <CartesianGrid vertical={false} stroke="#f0efed" strokeDasharray="3 3" />
          <XAxis dataKey="label" tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: "#a8a29e" }} minTickGap={12} />
          <YAxis hide />
          <Tooltip cursor={{ fill: "#fafaf9" }} contentStyle={{ borderRadius: 10, border: "1px solid #e7e5e4", fontSize: 12 }} formatter={(value) => [formatter(value), valueLabel]} />
          <Bar dataKey="value" fill={color} radius={[4, 4, 0, 0]} maxBarSize={28} />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}
