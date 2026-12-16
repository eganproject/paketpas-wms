"use client";

import { DateRangePicker, standardPresets } from "@/components/ui/date-picker";
import { useQueryState } from "@/hooks/use-query-state";
import { todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { DateRangeValue } from "./types";

/**
 * Saringan rentang tanggal yang disimpan di alamat (from, to). Tanpa tanggal
 * berarti hari ini di Laravel, jadi "Semua tanggal" dikirim sebagai
 * range=semua.
 */
export function DateRangeFilter({
  label = "Rentang tanggal",
  range,
  allowAll = true,
  resetKeys = [],
  className,
  hideLabel,
}: {
  label?: string;
  /** Rentang yang benar-benar dipakai server (bila dikirim). */
  range?: DateRangeValue | null;
  allowAll?: boolean;
  /** Kunci halaman lain yang ikut dikosongkan saat rentang berubah. */
  resetKeys?: string[];
  className?: string;
  /** Label hanya untuk pembaca layar (di baris alat yang sudah jelas). */
  hideLabel?: boolean;
}) {
  const { get, update } = useQueryState();
  const today = todayIso();
  const isAll = get("range") === "semua";
  const from = isAll ? "" : (range?.from ?? (get("from") || (get("to") ? "" : today)));
  const to = isAll ? "" : (range?.to ?? (get("to") || (get("from") ? "" : today)));
  const extra = Object.fromEntries(resetKeys.map((key) => [key, null]));

  return (
    <RangeField label={label} className={className} hideLabel={hideLabel}>
      <DateRangePicker
        label={label}
        from={from}
        to={to}
        all={isAll}
        presets={standardPresets({ allowAll })}
        onChange={(next) => update({ from: next.all ? null : next.from, to: next.all ? null : next.to, range: next.all ? "semua" : null, ...extra })}
      />
    </RangeField>
  );
}

/** Label kecil di atas kolom rentang, sama di semua halaman. */
export function RangeField({ label, className, children, hideLabel }: { label: string; className?: string; children: React.ReactNode; hideLabel?: boolean }) {
  return (
    <div className={cn("flex min-w-0 flex-col gap-1.5", className)}>
      <span className={hideLabel ? "sr-only" : "text-xs font-medium text-stone-500"}>{label}</span>
      {children}
    </div>
  );
}
