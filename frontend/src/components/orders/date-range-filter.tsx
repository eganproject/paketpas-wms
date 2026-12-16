"use client";

import { Icons } from "@/components/icons";
import { Input } from "@/components/ui/input";
import { useQueryState } from "@/hooks/use-query-state";
import { todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { DateRangeValue } from "./types";
import { addDays, dmy } from "./utils";

/**
 * Rentang tanggal seperti <x-ui.date-filter>: dua tanggal (from/to), pintasan
 * Hari ini · 7 hari · Bulan ini · Semua tanggal. Tanpa tanggal berarti hari
 * ini di Laravel, jadi "Semua tanggal" dikirim sebagai range=semua.
 */
export function DateRangeFilter({
  label = "Rentang tanggal",
  range,
  allowAll = true,
  resetKeys = [],
  className,
}: {
  label?: string;
  /** Rentang yang benar-benar dipakai server (bila dikirim). */
  range?: DateRangeValue | null;
  allowAll?: boolean;
  /** Kunci halaman lain yang ikut dikosongkan saat rentang berubah. */
  resetKeys?: string[];
  className?: string;
}) {
  const { get, update } = useQueryState();
  const today = todayIso();
  const isAll = get("range") === "semua";
  const from = isAll ? "" : (range?.from ?? (get("from") || (get("to") ? "" : today)));
  const to = isAll ? "" : (range?.to ?? (get("to") || (get("from") ? "" : today)));
  const extra = Object.fromEntries(resetKeys.map((key) => [key, null]));

  const set = (nextFrom: string | null, nextTo: string | null, all = false) =>
    update({ from: all ? null : nextFrom, to: all ? null : nextTo, range: all ? "semua" : null, ...extra });

  const monthStart = `${today.slice(0, 8)}01`;
  const presets: Array<{ key: string; label: string; active: boolean; apply: () => void }> = [
    { key: "today", label: "Hari ini", active: !isAll && from === today && to === today, apply: () => set(today, today) },
    { key: "7", label: "7 hari", active: !isAll && from === addDays(today, -6) && to === today, apply: () => set(addDays(today, -6), today) },
    { key: "month", label: "Bulan ini", active: !isAll && from === monthStart && to === today, apply: () => set(monthStart, today) },
  ];
  if (allowAll) presets.push({ key: "all", label: "Semua tanggal", active: isAll, apply: () => set(null, null, true) });

  const openEnd = from && !to ? "Tanpa batas akhir" : to && !from ? "Tanpa batas awal" : null;
  const caption = isAll ? "Semua tanggal" : from && to ? (from === to ? dmy(from) : `${dmy(from)} – ${dmy(to)}`) : from ? dmy(from) : to ? dmy(to) : "";

  return (
    <fieldset className={cn("min-w-0 space-y-1.5", className)}>
      <legend className="mb-1.5 flex items-center gap-1.5 text-xs text-stone-500">
        <Icons.calendar className="size-3.5" aria-hidden="true" /> {label}
        {caption ? <span className="font-medium text-stone-700">· {caption}</span> : null}
      </legend>
      <div className="flex flex-wrap items-center gap-2">
        <div className="flex items-center gap-1.5">
          <Input
            type="date"
            aria-label={`${label}: dari`}
            value={from}
            max={to || undefined}
            onChange={(e) => set(e.target.value || null, to || null)}
            className="h-9 w-[9.5rem]"
          />
          <span className="text-stone-400" aria-hidden="true">
            –
          </span>
          <Input
            type="date"
            aria-label={`${label}: sampai`}
            value={to}
            min={from || undefined}
            onChange={(e) => set(from || null, e.target.value || null)}
            className="h-9 w-[9.5rem]"
          />
        </div>
        <div className="flex flex-wrap gap-1" role="group" aria-label="Pintasan tanggal">
          {presets.map((preset) => (
            <button
              key={preset.key}
              type="button"
              aria-pressed={preset.active}
              onClick={preset.apply}
              className={cn(
                "h-8 rounded-md border px-2.5 text-xs transition-colors",
                preset.active ? "border-brand-300 bg-brand-50 font-medium text-brand-800" : "border-line bg-white text-stone-600 hover:border-stone-300 hover:text-ink",
              )}
            >
              {preset.label}
            </button>
          ))}
        </div>
      </div>
      {openEnd ? <p className="text-[11px] text-stone-500">{openEnd}</p> : null}
    </fieldset>
  );
}
