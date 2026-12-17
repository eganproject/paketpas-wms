"use client";

import { useEffect, useId, useMemo, useRef, useState } from "react";
import { Icons } from "@/components/icons";
import { controlClass } from "@/components/ui/input";
import { cn, matchesWords } from "@/lib/utils";

/** Satu barang di daftar cetak label (sama dengan item di qr-labels.js). */
export interface LabelItem {
  id: number;
  sku: string;
  name: string;
  variant: string;
}

export interface LabelChoice {
  key: string;
  section: "group" | "item";
  title: string;
  sku?: string;
  items: LabelItem[];
}

const LIMIT = 60;

const SECTIONS: Record<LabelChoice["section"], string> = {
  group: "Produk bervarian — tambah semua varian",
  item: "Barang / varian (per SKU)",
};

/**
 * Pencarian barang untuk dicetak (pengganti tom-select di Blade). Memilih
 * produk bervarian menambah semua variannya sekaligus; kotak dikosongkan
 * lagi setelah memilih supaya bisa langsung mencari barang berikutnya.
 */
export function LabelPicker({ choices, onPick, placeholder }: { choices: LabelChoice[]; onPick: (items: LabelItem[]) => void; placeholder: string }) {
  const id = useId();
  const listId = `${id}-list`;
  const [open, setOpen] = useState(false);
  const [term, setTerm] = useState("");
  const [active, setActive] = useState(0);
  const wrapper = useRef<HTMLDivElement>(null);
  const listRef = useRef<HTMLUListElement>(null);

  const matches = useMemo(() => {
    const needle = term.trim().toLowerCase();
    const list = needle ? choices.filter((c) => matchesWords(`${c.sku ?? ""} ${c.title}`, needle)) : choices;
    return list.slice(0, LIMIT);
  }, [choices, term]);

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

  const choose = (choice: LabelChoice) => {
    onPick(choice.items);
    setTerm("");
    setActive(0);
  };

  return (
    <div ref={wrapper} className="relative">
      <Icons.search aria-hidden="true" className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-stone-400" />
      <input
        type="text"
        role="combobox"
        aria-label="Cari barang untuk dicetak"
        aria-expanded={open}
        aria-controls={listId}
        aria-autocomplete="list"
        aria-activedescendant={open && matches[active] ? `${id}-opt-${matches[active].key}` : undefined}
        autoComplete="off"
        className={cn(controlClass, "h-10 pl-9")}
        placeholder={placeholder}
        value={term}
        onFocus={() => setOpen(true)}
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
            if (open && matches[active]) choose(matches[active]);
          } else if (e.key === "Escape") {
            setOpen(false);
            setTerm("");
          } else if (e.key === "Tab") {
            setOpen(false);
          }
        }}
      />
      {open ? (
        <ul ref={listRef} id={listId} role="listbox" aria-label="Hasil pencarian barang" className="absolute z-30 mt-1 max-h-72 w-full overflow-auto rounded-lg border border-line bg-white py-1 text-sm shadow-lg">
          {matches.length === 0 ? <li className="px-3 py-2 text-stone-500">Barang tidak ditemukan.</li> : null}
          {matches.map((choice, index) => {
            const heading = index === 0 || matches[index - 1].section !== choice.section;
            return (
              <li key={choice.key} role="presentation">
                {heading ? (
                  <p className="px-3 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-wide text-stone-400" aria-hidden="true">
                    {SECTIONS[choice.section]}
                  </p>
                ) : null}
                <div
                  id={`${id}-opt-${choice.key}`}
                  data-index={index}
                  role="option"
                  aria-selected={index === active}
                  onMouseDown={(e) => {
                    e.preventDefault();
                    choose(choice);
                  }}
                  onMouseEnter={() => setActive(index)}
                  className={cn("cursor-pointer px-3 py-2", index === active && "bg-stone-100")}
                >
                  {choice.section === "group" ? (
                    <span className="text-ink">
                      {choice.title} <span className="text-stone-500">— semua varian ({choice.items.length})</span>
                    </span>
                  ) : (
                    <>
                      <span className="font-mono text-xs text-stone-500">{choice.sku}</span> <span className="text-ink">— {choice.title}</span>
                    </>
                  )}
                </div>
              </li>
            );
          })}
        </ul>
      ) : null}
    </div>
  );
}
