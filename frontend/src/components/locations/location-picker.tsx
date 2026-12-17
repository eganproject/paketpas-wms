"use client";

import { useEffect, useId, useMemo, useRef, useState } from "react";
import { Icons } from "@/components/icons";
import { controlClass } from "@/components/ui/input";
import { cn } from "@/lib/utils";

export interface LocationPickerOption {
  value: string;
  label: string;
  /** Teks kecil di samping kode, mis. isi rak. */
  hint?: string;
}

const LIMIT = 60;

/**
 * Pilih lokasi rak dengan mengetik atau memindai kode (QR label lokasi berisi
 * kodenya). Enter memakai lokasi yang kodenya sama persis, atau baris yang
 * disorot. Pilihan kosong (`emptyLabel`) bisa dipilih bila diberikan.
 */
export function LocationPicker({
  options,
  value,
  onChange,
  placeholder = "Ketik / scan kode lokasi…",
  emptyLabel,
  invalid,
  id: idProp,
  label,
  className,
  size = "md",
}: {
  options: LocationPickerOption[];
  value: string;
  onChange: (value: string) => void;
  placeholder?: string;
  emptyLabel?: string;
  invalid?: boolean;
  id?: string;
  label?: string;
  className?: string;
  size?: "sm" | "md";
}) {
  const generated = useId();
  const id = idProp ?? generated;
  const listId = `${id}-list`;
  const items = useMemo(() => (emptyLabel !== undefined ? [{ value: "", label: emptyLabel }, ...options] : options), [options, emptyLabel]);
  const selected = items.find((o) => o.value === String(value));
  const [open, setOpen] = useState(false);
  const [term, setTerm] = useState("");
  const [active, setActive] = useState(0);
  const wrapper = useRef<HTMLDivElement>(null);
  const listRef = useRef<HTMLUListElement>(null);

  const matches = useMemo(() => {
    const needle = term.trim().toUpperCase();
    const list = needle ? items.filter((o) => o.value !== "" && `${o.label} ${o.hint ?? ""}`.toUpperCase().includes(needle)) : items;
    return list.slice(0, LIMIT);
  }, [items, term]);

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

  const choose = (option: LocationPickerOption) => {
    onChange(option.value);
    setTerm("");
    setOpen(false);
  };

  return (
    <div ref={wrapper} className={cn("relative", className)}>
      <input
        id={id}
        type="text"
        role="combobox"
        aria-expanded={open}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-invalid={invalid || undefined}
        aria-label={label}
        autoComplete="off"
        className={cn(controlClass, "pr-8 font-mono", size === "sm" ? "h-8 text-xs" : "h-10")}
        placeholder={selected ? selected.label : placeholder}
        value={open ? term : selected && selected.value !== "" ? selected.label : ""}
        onFocus={() => {
          setOpen(true);
          setTerm("");
          setActive(Math.max(0, items.findIndex((o) => o.value === String(value))));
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
            e.preventDefault();
            // Hasil scan: kode persis (isi QR bisa berupa alamat, ambil bagian akhir).
            const scanned = term.trim().split("/").pop()?.toUpperCase() ?? "";
            const exact = scanned ? items.find((o) => o.value !== "" && o.label.split(" · ")[0].toUpperCase() === scanned) : undefined;
            if (exact) choose(exact);
            else if (open && matches[active]) choose(matches[active]);
          } else if (e.key === "Escape") {
            setOpen(false);
            setTerm("");
          } else if (e.key === "Tab") {
            setOpen(false);
          }
        }}
      />
      <Icons.mapPin aria-hidden="true" className="pointer-events-none absolute right-2.5 top-1/2 size-3.5 -translate-y-1/2 text-stone-400" />
      {open ? (
        <ul ref={listRef} id={listId} role="listbox" className="absolute z-30 mt-1 max-h-64 w-full min-w-48 overflow-auto rounded-lg border border-line bg-white py-1 text-sm shadow-lg">
          {matches.length === 0 ? <li className="px-3 py-2 text-stone-500">Lokasi tidak ditemukan.</li> : null}
          {matches.map((option, index) => (
            <li
              key={option.value || "kosong"}
              data-index={index}
              role="option"
              aria-selected={option.value === String(value)}
              onMouseDown={(e) => {
                e.preventDefault();
                choose(option);
              }}
              onMouseEnter={() => setActive(index)}
              className={cn("cursor-pointer px-3 py-1.5", index === active && "bg-stone-100", option.value === String(value) && "font-medium")}
            >
              <span className={cn(option.value === "" ? "text-stone-500" : "font-mono text-ink")}>{option.label}</span>
              {option.hint ? <span className="ml-1.5 text-[11px] text-stone-400">{option.hint}</span> : null}
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}
