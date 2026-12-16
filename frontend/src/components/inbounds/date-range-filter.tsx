"use client";

import { RangeField } from "@/components/orders/date-range-filter";
import { DateRangePicker } from "@/components/ui/date-picker";
import { todayIso } from "@/lib/format";

/**
 * Saringan rentang tanggal.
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
  const current = effectiveRange(value);
  return (
    <RangeField label={label} className={className}>
      <DateRangePicker
        label={label}
        from={current.from}
        to={current.to}
        all={current.all}
        onChange={(next) => onChange({ from: next.all ? null : next.from, to: next.all ? null : next.to, range: next.all ? "semua" : null })}
      />
    </RangeField>
  );
}
