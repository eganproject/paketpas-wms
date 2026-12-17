"use client";

import { useEffect, useId, useMemo, useRef, useState } from "react";
import { Icons } from "@/components/icons";
import { controlClass } from "@/components/ui/input";
import { cn, matchesWords } from "@/lib/utils";

export interface PickerOption {
  id: number;
  sku: string;
  name: string;
}

const LIMIT = 50;

/**
 * Pilihan barang yang bisa dicari (pengganti tom-select di Blade).
 * Ketik SKU atau nama, panah atas/bawah untuk memilih, Enter untuk memakai.
 */
export function ProductPicker({
  options,
  value,
  onChange,
  placeholder = "Pilih barang…",
  invalid,
  id: idProp,
  "aria-describedby": describedBy,
  label,
}: {
  options: PickerOption[];
  value: string;
  onChange: (id: string) => void;
  placeholder?: string;
  invalid?: boolean;
  id?: string;
  "aria-describedby"?: string;
  label?: string;
}) {
  const generated = useId();
  const id = idProp ?? generated;
  const listId = `${id}-list`;
  const selected = options.find((o) => String(o.id) === String(value));
  const [open, setOpen] = useState(false);
  const [term, setTerm] = useState("");
  const [active, setActive] = useState(0);
  const wrapper = useRef<HTMLDivElement>(null);
  const listRef = useRef<HTMLUListElement>(null);

  const matches = useMemo(() => {
    const needle = term.trim().toLowerCase();
    const list = needle ? options.filter((o) => matchesWords(`${o.sku} ${o.name}`, needle)) : options;
    return list.slice(0, LIMIT);
  }, [options, term]);

  useEffect(() => {
    if (!open) return;
    const close = (event: MouseEvent) => {
      if (!wrapper.current?.contains(event.target as Node)) setOpen(false);
    };
    document.addEventListener("mousedown", close);
    return () => document.removeEventListener("mousedown", close);
  }, [open]);

  useEffect(() => {
    listRef.current?.querySelector<HTMLElement>(`[data-index="${active}"]`)?.scrollIntoView({ block: "nearest" });
  }, [active]);

  const choose = (option: PickerOption) => {
    onChange(String(option.id));
    setTerm("");
    setOpen(false);
  };

  return (
    <div ref={wrapper} className="relative">
      <input
        id={id}
        type="text"
        role="combobox"
        aria-expanded={open}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={open && matches[active] ? `${id}-opt-${matches[active].id}` : undefined}
        aria-invalid={invalid || undefined}
        aria-describedby={describedBy}
        aria-label={label}
        autoComplete="off"
        className={cn(controlClass, "h-10 pr-9")}
        placeholder={selected ? `${selected.sku} · ${selected.name}` : placeholder}
        value={open ? term : selected ? `${selected.sku} · ${selected.name}` : ""}
        onFocus={() => {
          setOpen(true);
          setTerm("");
          setActive(Math.max(0, matches.findIndex((o) => String(o.id) === String(value))));
        }}
        onChange={(e) => {
          setTerm(e.target.value);
          setActive(0);
          setOpen(true);
        }}
        onKeyDown={(e) => {
          if (e.key === "ArrowDown") {
            e.preventDefault();
            setOpen(true);
            setActive((i) => Math.min(matches.length - 1, i + 1));
          } else if (e.key === "ArrowUp") {
            e.preventDefault();
            setActive((i) => Math.max(0, i - 1));
          } else if (e.key === "Enter") {
            if (open && matches[active]) {
              e.preventDefault();
              choose(matches[active]);
            }
          } else if (e.key === "Escape") {
            setOpen(false);
            setTerm("");
          } else if (e.key === "Tab") {
            setOpen(false);
          }
        }}
      />
      <Icons.chevronsUpDown aria-hidden="true" className="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-stone-400" />
      {open ? (
        <ul
          ref={listRef}
          id={listId}
          role="listbox"
          className="absolute z-30 mt-1 max-h-64 w-full overflow-auto rounded-lg border border-line bg-white py-1 text-sm shadow-lg"
        >
          {matches.length === 0 ? <li className="px-3 py-2 text-stone-500">Barang tidak ditemukan.</li> : null}
          {matches.map((option, index) => (
            <li
              key={option.id}
              id={`${id}-opt-${option.id}`}
              data-index={index}
              role="option"
              aria-selected={String(option.id) === String(value)}
              onMouseDown={(e) => {
                e.preventDefault();
                choose(option);
              }}
              onMouseEnter={() => setActive(index)}
              className={cn("cursor-pointer px-3 py-2", index === active && "bg-stone-100", String(option.id) === String(value) && "font-medium")}
            >
              <span className="font-mono text-xs text-stone-500">{option.sku}</span> <span className="text-ink">{option.name}</span>
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}
