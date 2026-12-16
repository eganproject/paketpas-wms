"use client";

import { useEffect, useRef, useState, type ReactNode } from "react";
import { Icons } from "@/components/icons";
import { cn } from "@/lib/utils";
import { controlClass } from "./input";

export interface Chip {
  value: string;
  label: ReactNode;
  count?: number | null;
}

/** Pilihan cepat di atas tabel (Semua produk · Stok menipis · ...). */
export function FilterChips({ chips, value, onChange, label = "Saring" }: { chips: Chip[]; value: string; onChange: (value: string) => void; label?: string }) {
  return (
    <div role="radiogroup" aria-label={label} className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1 scrollbar-thin">
      {chips.map((chip) => {
        const active = chip.value === value;
        return (
          <button
            key={chip.value}
            type="button"
            role="radio"
            aria-checked={active}
            onClick={() => onChange(chip.value)}
            className={cn(
              "inline-flex h-9 shrink-0 items-center gap-1.5 rounded-lg border px-3 text-[13px] font-medium transition-colors",
              active ? "border-stone-200 bg-stone-100 text-ink" : "border-line bg-white text-stone-600 hover:border-stone-300 hover:text-ink",
            )}
          >
            {chip.label}
            {chip.count !== undefined && chip.count !== null ? (
              <span className={cn("rounded px-1.5 text-[11px] tabular", active ? "bg-white text-ink" : "bg-stone-100 text-stone-500")}>{chip.count}</span>
            ) : null}
          </button>
        );
      })}
    </div>
  );
}

/** Kotak cari dengan jeda ketik (debounce) 350 ms. */
export function SearchInput({
  value,
  onChange,
  placeholder = "Cari…",
  className,
  autoFocus,
}: {
  value: string;
  onChange: (value: string) => void;
  placeholder?: string;
  className?: string;
  autoFocus?: boolean;
}) {
  const [text, setText] = useState(value);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const latest = useRef(onChange);
  useEffect(() => {
    latest.current = onChange;
  }, [onChange]);

  useEffect(() => setText(value), [value]);
  useEffect(() => () => {
    if (timer.current) clearTimeout(timer.current);
  }, []);

  return (
    <div className={cn("relative", className)}>
      <Icons.search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-stone-400" aria-hidden="true" />
      <input
        type="search"
        value={text}
        autoFocus={autoFocus}
        placeholder={placeholder}
        aria-label={placeholder}
        onChange={(event) => {
          const next = event.target.value;
          setText(next);
          if (timer.current) clearTimeout(timer.current);
          timer.current = setTimeout(() => latest.current(next), 350);
        }}
        onKeyDown={(event) => {
          if (event.key === "Enter") {
            if (timer.current) clearTimeout(timer.current);
            latest.current(text);
          }
        }}
        className={cn(controlClass, "h-9 pl-9 [&::-webkit-search-cancel-button]:appearance-none")}
      />
      {text ? (
        <button
          type="button"
          onClick={() => {
            setText("");
            latest.current("");
          }}
          className="absolute top-1/2 right-2 -translate-y-1/2 rounded p-1 text-stone-400 hover:text-ink"
          aria-label="Hapus pencarian"
        >
          <Icons.close className="size-3.5" />
        </button>
      ) : null}
    </div>
  );
}

/** Baris alat di atas tabel: cari, filter, aksi. Membungkus rapi di HP. */
export function Toolbar({ children, className }: { children: ReactNode; className?: string }) {
  return <div className={cn("flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center", className)}>{children}</div>;
}
