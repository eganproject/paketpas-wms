"use client";

import { useId } from "react";
import { Input } from "@/components/ui/input";
import { todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";

/**
 * Saringan rentang tanggal (components/ui/date-filter.blade.php).
 *
 * Nilainya tetap dua parameter alamat, from dan to, ditambah range=semua
 * untuk "Semua tanggal". Tanpa ketiganya Laravel memakai hari ini
 * (App\Support\DateRange::fromRequest), jadi tampilannya juga begitu.
 */
export interface DateRangeValue {
  from: string;
  to: string;
  range: string;
}

export type DateRangeChange = { from: string | null; to: string | null; range: string | null };

function shift(iso: string, days: number): string {
  const [y, m, d] = iso.split("-").map(Number);
  const date = new Date(Date.UTC(y, m - 1, d + days));
  return date.toISOString().slice(0, 10);
}

/** Rentang yang benar-benar dipakai Laravel. */
export function effectiveRange(value: DateRangeValue): { from: string; to: string; all: boolean } {
  if (value.range === "semua") return { from: "", to: "", all: true };
  if (!value.from && !value.to) {
    const today = todayIso();
    return { from: today, to: today, all: false };
  }
  return { from: value.from, to: value.to, all: false };
}

export function DateRangeFilter({
  label = "Rentang tanggal",
  value,
  onChange,
  className,
}: {
  label?: string;
  value: DateRangeValue;
  onChange: (change: DateRangeChange) => void;
  className?: string;
}) {
  const id = useId();
  const today = todayIso();
  const current = effectiveRange(value);
  const presets = [
    { key: "today", label: "Hari ini", from: today, to: today },
    { key: "7", label: "7 hari", from: shift(today, -6), to: today },
    { key: "month", label: "Bulan ini", from: `${today.slice(0, 8)}01`, to: today },
  ];
  const active = current.all ? "all" : presets.find((p) => p.from === current.from && p.to === current.to)?.key;

  return (
    <fieldset className={cn("min-w-0 space-y-1.5", className)}>
      <legend className="mb-1.5 text-[13px] font-medium text-stone-700">{label}</legend>
      <div className="grid grid-cols-2 gap-2">
        <div>
          <label htmlFor={`${id}-from`} className="sr-only">
            Dari tanggal
          </label>
          <Input
            id={`${id}-from`}
            type="date"
            value={current.from}
            max={current.to || undefined}
            onChange={(e) => onChange({ from: e.target.value || null, to: current.to || null, range: null })}
            className="h-9"
          />
        </div>
        <div>
          <label htmlFor={`${id}-to`} className="sr-only">
            Sampai tanggal
          </label>
          <Input
            id={`${id}-to`}
            type="date"
            value={current.to}
            min={current.from || undefined}
            onChange={(e) => onChange({ from: current.from || null, to: e.target.value || null, range: null })}
            className="h-9"
          />
        </div>
      </div>
      <div className="flex flex-wrap gap-1.5" role="group" aria-label={`Pilihan cepat ${label.toLowerCase()}`}>
        {presets.map((preset) => (
          <button
            key={preset.key}
            type="button"
            aria-pressed={active === preset.key}
            onClick={() => onChange({ from: preset.from, to: preset.to, range: null })}
            className={cn(
              "rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset transition-colors",
              active === preset.key ? "bg-ink text-white ring-ink" : "bg-white text-stone-600 ring-line hover:bg-stone-50",
            )}
          >
            {preset.label}
          </button>
        ))}
        <button
          type="button"
          aria-pressed={active === "all"}
          onClick={() => onChange({ from: null, to: null, range: "semua" })}
          className={cn(
            "rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset transition-colors",
            active === "all" ? "bg-ink text-white ring-ink" : "bg-white text-stone-600 ring-line hover:bg-stone-50",
          )}
        >
          Semua tanggal
        </button>
      </div>
      {current.all ? <p className="text-xs text-stone-500">Menampilkan semua tanggal.</p> : null}
      {!current.all && current.from && !current.to ? <p className="text-xs text-stone-500">Tanpa batas akhir</p> : null}
      {!current.all && current.to && !current.from ? <p className="text-xs text-stone-500">Tanpa batas awal</p> : null}
    </fieldset>
  );
}
