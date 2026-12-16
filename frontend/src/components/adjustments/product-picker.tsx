"use client";

/**
 * Kotak pilih barang yang bisa dicari (pengganti Tom Select di Blade).
 * Ketik SKU, barcode, atau nama; Enter memilih yang disorot, dan kode yang
 * persis sama dengan SKU/barcode langsung dipilih (pemindai barcode bisa
 * dipakai di kotak ini).
 */

import { useEffect, useId, useMemo, useRef, useState, type ReactNode } from "react";
import { Icons } from "@/components/icons";
import { controlClass } from "@/components/ui/input";
import { cn } from "@/lib/utils";

export interface CatalogProduct {
  id: number;
  sku: string;
  name: string;
  unit: string;
  barcode?: string | null;
}

export function matchProducts<T extends CatalogProduct>(products: T[], term: string, limit = 50): T[] {
  const q = term.trim().toLowerCase();
  if (!q) return products.slice(0, limit);
  const words = q.split(/\s+/).filter(Boolean);
  return products
    .filter((p) => {
      const hay = `${p.sku} ${p.barcode ?? ""} ${p.name}`.toLowerCase();
      return words.every((w) => hay.includes(w));
    })
    .slice(0, limit);
}

export function exactProduct<T extends CatalogProduct>(products: T[], code: string): T | undefined {
  const c = code.trim().toUpperCase();
  if (!c) return undefined;
  return products.find((p) => p.sku.toUpperCase() === c || (p.barcode ?? "").toUpperCase() === c);
}

export function ProductPicker<T extends CatalogProduct>({
  products,
  value,
  onChange,
  placeholder = "Pilih barang…",
  id,
  invalid,
  renderMeta,
  ariaLabel,
}: {
  products: T[];
  value: number | null;
  onChange: (product: T | null) => void;
  placeholder?: string;
  id?: string;
  invalid?: boolean;
  renderMeta?: (product: T) => ReactNode;
  ariaLabel?: string;
}) {
  const listId = useId();
  const [open, setOpen] = useState(false);
  const [term, setTerm] = useState("");
  const [highlight, setHighlight] = useState(0);
  const wrapper = useRef<HTMLDivElement>(null);
  const input = useRef<HTMLInputElement>(null);

  const selected = useMemo(() => products.find((p) => p.id === value) ?? null, [products, value]);
  const matches = useMemo(() => matchProducts(products, term), [products, term]);

  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent) => {
      if (wrapper.current && !wrapper.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener("mousedown", close);
    return () => document.removeEventListener("mousedown", close);
  }, [open]);

  const choose = (product: T) => {
    onChange(product);
    setTerm("");
    setOpen(false);
  };

  return (
    <div ref={wrapper} className="relative">
      <div className="relative">
        <Icons.search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-stone-400" aria-hidden="true" />
        <input
          ref={input}
          id={id}
          type="text"
          role="combobox"
          aria-label={ariaLabel}
          aria-expanded={open}
          aria-controls={listId}
          aria-autocomplete="list"
          aria-invalid={invalid || undefined}
          autoComplete="off"
          value={open ? term : selected ? `${selected.sku} · ${selected.name}` : ""}
          placeholder={selected ? `${selected.sku} · ${selected.name}` : placeholder}
          onFocus={() => {
            setOpen(true);
            setHighlight(0);
          }}
          onChange={(e) => {
            setTerm(e.target.value);
            setOpen(true);
            setHighlight(0);
          }}
          onKeyDown={(e) => {
            if (e.key === "ArrowDown") {
              e.preventDefault();
              setOpen(true);
              setHighlight((h) => Math.min(h + 1, Math.max(0, matches.length - 1)));
            } else if (e.key === "ArrowUp") {
              e.preventDefault();
              setHighlight((h) => Math.max(0, h - 1));
            } else if (e.key === "Enter") {
              e.preventDefault();
              const exact = exactProduct(products, term);
              const pick = exact ?? matches[highlight];
              if (pick) choose(pick);
            } else if (e.key === "Escape") {
              setOpen(false);
            }
          }}
          className={cn(controlClass, "pl-9", invalid && "border-red-300")}
        />
      </div>
      {open ? (
        <ul id={listId} role="listbox" className="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-xl border border-line bg-white py-1 shadow-lg">
          {matches.length === 0 ? (
            <li className="px-3 py-2.5 text-sm text-stone-400">Tidak ada barang yang cocok.</li>
          ) : (
            matches.map((product, index) => (
              <li key={product.id} role="option" aria-selected={product.id === value}>
                <button
                  type="button"
                  onMouseDown={(e) => e.preventDefault()}
                  onClick={() => choose(product)}
                  onMouseEnter={() => setHighlight(index)}
                  className={cn("flex w-full items-center gap-3 px-3 py-2 text-left text-sm", index === highlight ? "bg-stone-100" : "hover:bg-stone-50")}
                >
                  <span className="min-w-0 flex-1">
                    <span className="block truncate font-medium text-ink">{product.name}</span>
                    <span className="font-mono text-[11px] text-stone-500">SKU {product.sku}</span>
                  </span>
                  {renderMeta ? <span className="shrink-0 text-right text-xs text-stone-500">{renderMeta(product)}</span> : null}
                  {product.id === value ? <Icons.check className="size-4 shrink-0 text-ink" aria-hidden="true" /> : null}
                </button>
              </li>
            ))
          )}
        </ul>
      ) : null}
    </div>
  );
}
