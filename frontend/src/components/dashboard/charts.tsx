"use client";

import type { ReactNode } from "react";
import { Bar, CartesianGrid, ComposedChart, Legend, Line, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

/** Satu baris tahap/ekspedisi: label, angka, bilah, dan keterangan. */
export function StageBar({
  label,
  icon,
  value,
  max,
  hint,
  tone = "bg-stone-100 text-stone-700",
  bar = "bg-sky-500",
}: {
  label: string;
  icon?: ReactNode;
  value: number;
  max: number;
  hint?: ReactNode;
  tone?: string;
  bar?: string;
}) {
  const pct = max > 0 ? Math.round((value / max) * 100) : 0;
  return (
    <div>
      <div className="mb-1.5 flex items-center justify-between gap-2">
        <span className="flex min-w-0 items-center gap-1.5 text-sm font-medium text-stone-800 [&_svg]:size-3.5 [&_svg]:shrink-0 [&_svg]:text-stone-400">
          {icon}
          <span className="truncate">{label}</span>
        </span>
        <span className={cn("shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold tabular", tone)}>{formatNumber(value)}</span>
      </div>
      <div className="h-1.5 w-full overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
        <div className={cn("h-full rounded-full", bar)} style={{ width: `${pct}%` }} />
      </div>
      {hint ? <p className="mt-1 text-[11px] text-stone-400">{hint}</p> : null}
    </div>
  );
}

/** Unit masuk & terkirim (batang) dan pesanan masuk (garis) per hari. */
export function ActivityTrend({ data }: { data: Array<{ date: string; inbound: number; outbound: number; orders: number }> }) {
  const rows = data.map((d) => ({ ...d, label: `${d.date.slice(8, 10)}/${d.date.slice(5, 7)}` }));
  const total = (key: "inbound" | "outbound" | "orders") => data.reduce((s, d) => s + d[key], 0);
  return (
    <figure>
      <figcaption className="sr-only">
        14 hari terakhir: {formatNumber(total("inbound"))} unit masuk, {formatNumber(total("outbound"))} unit terkirim, {formatNumber(total("orders"))} pesanan masuk.
      </figcaption>
      <div className="h-56 -mx-2" aria-hidden="true">
        <ResponsiveContainer width="100%" height="100%">
          <ComposedChart data={rows} margin={{ top: 8, right: 8, bottom: 0, left: 8 }}>
            <CartesianGrid vertical={false} stroke="#f0efed" strokeDasharray="3 3" />
            <XAxis dataKey="label" tickLine={false} axisLine={false} tick={{ fontSize: 11, fill: "#a8a29e" }} minTickGap={12} />
            <YAxis yAxisId="units" hide />
            <YAxis yAxisId="orders" hide orientation="right" />
            <Tooltip contentStyle={{ borderRadius: 10, border: "1px solid #e7e5e4", fontSize: 12 }} formatter={(value, name) => [formatNumber(value), name]} />
            <Legend iconType="circle" iconSize={8} wrapperStyle={{ fontSize: 12 }} />
            <Bar yAxisId="units" dataKey="inbound" name="Unit masuk" fill="#10b981" radius={[3, 3, 0, 0]} maxBarSize={18} />
            <Bar yAxisId="units" dataKey="outbound" name="Unit terkirim" fill="#0ea5e9" radius={[3, 3, 0, 0]} maxBarSize={18} />
            <Line yAxisId="orders" type="monotone" dataKey="orders" name="Pesanan masuk" stroke="#f59e0b" strokeWidth={2} dot={false} />
          </ComposedChart>
        </ResponsiveContainer>
      </div>
    </figure>
  );
}
