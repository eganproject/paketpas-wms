"use client";

import { useId, useState, type ReactNode } from "react";
import { cn } from "@/lib/utils";

export interface PillOption {
  value: string;
  label: ReactNode;
  icon?: ReactNode;
  title?: string;
}

/**
 * Baris pilihan sekali klik (Marketplace · Toko · Kurir) seperti pil di Blade:
 * label di kiri, "Semua" lalu pilihannya. Bila lebih dari `limit`, sisanya
 * disembunyikan di balik tombol "Lainnya (n)".
 */
export function PillFilter({
  label,
  options,
  value,
  onChange,
  allLabel = "Semua",
  limit,
  showAll = true,
}: {
  label: string;
  options: PillOption[];
  value: string;
  onChange: (value: string) => void;
  allLabel?: string;
  limit?: number;
  showAll?: boolean;
}) {
  const [more, setMore] = useState(false);
  const labelId = useId();
  const hiddenCount = limit && options.length > limit ? options.length - limit : 0;
  const pill = (active: boolean) =>
    cn(
      "inline-flex h-8 max-w-56 items-center gap-1.5 rounded-md border px-2.5 text-xs whitespace-nowrap transition-colors",
      active ? "border-brand-400 bg-brand-50 font-medium text-brand-800" : "border-line bg-white text-stone-600 hover:border-stone-300 hover:text-ink",
    );

  return (
    <div className="flex flex-col gap-1.5 sm:flex-row sm:items-start">
      <span className="w-24 shrink-0 pt-1.5 text-xs text-stone-500" id={labelId}>
        {label}
      </span>
      <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-labelledby={labelId}>
        {showAll ? (
          <button type="button" role="radio" aria-checked={value === ""} className={pill(value === "")} onClick={() => onChange("")}>
            {allLabel}
          </button>
        ) : null}
        {options.map((option, index) => {
          const active = value === option.value;
          if (hiddenCount && !more && index >= (limit ?? 0) && !active) return null;
          return (
            <button key={option.value} type="button" role="radio" aria-checked={active} title={option.title} className={pill(active)} onClick={() => onChange(option.value)}>
              {option.icon}
              <span className="truncate">{option.label}</span>
            </button>
          );
        })}
        {hiddenCount ? (
          <button type="button" className="px-1.5 text-xs font-medium text-brand-700 hover:underline" onClick={() => setMore((m) => !m)} aria-expanded={more}>
            {more ? "Lebih sedikit" : `Lainnya (${hiddenCount})`}
          </button>
        ) : null}
      </div>
    </div>
  );
}
