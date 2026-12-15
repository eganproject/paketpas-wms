"use client";

import type { KeyboardEvent, ReactNode } from "react";
import { Icons } from "@/components/icons";
import { cn } from "@/lib/utils";
import { EmptyState, Skeleton } from "./feedback";

export interface Column<T> {
  key: string;
  header: ReactNode;
  cell: (row: T, index: number) => ReactNode;
  align?: "left" | "right" | "center";
  className?: string;
  headerClassName?: string;
  /** Kunci urut yang dikirim ke Laravel (?sort=...). */
  sortKey?: string;
  /** Sembunyikan di kartu HP (kolom sekunder). */
  hideOnMobile?: boolean;
  /** Label di kartu HP; default = header. */
  mobileLabel?: ReactNode;
  /** Kolom utama: jadi judul kartu di HP. */
  primary?: boolean;
  width?: string;
}

export interface SortState {
  key: string;
  direction: "asc" | "desc";
}

/**
 * Tabel gaya nomor 5. Di layar ≥ md tampil sebagai tabel; di HP setiap
 * baris menjadi kartu (kolom utama di atas, kolom lain sebagai label–nilai).
 */
export function DataTable<T>({
  rows,
  columns,
  rowKey,
  onRowClick,
  activeKey,
  selectable,
  selected,
  onSelectedChange,
  loading,
  empty,
  sort,
  onSortChange,
  mobileCard,
  rowClassName,
  caption,
  footer,
  dense,
}: {
  rows: T[];
  columns: Column<T>[];
  rowKey: (row: T) => string | number;
  onRowClick?: (row: T) => void;
  activeKey?: string | number | null;
  selectable?: boolean;
  selected?: Array<string | number>;
  onSelectedChange?: (keys: Array<string | number>) => void;
  loading?: boolean;
  empty?: ReactNode;
  sort?: SortState | null;
  onSortChange?: (sort: SortState) => void;
  mobileCard?: (row: T) => ReactNode;
  rowClassName?: (row: T) => string | undefined;
  caption?: string;
  footer?: ReactNode;
  dense?: boolean;
}) {
  const selectedSet = new Set(selected ?? []);
  const allSelected = rows.length > 0 && rows.every((row) => selectedSet.has(rowKey(row)));

  const toggle = (key: string | number) => {
    const next = new Set(selectedSet);
    if (next.has(key)) next.delete(key);
    else next.add(key);
    onSelectedChange?.([...next]);
  };

  const toggleAll = () => onSelectedChange?.(allSelected ? [] : rows.map(rowKey));

  const onKey = (event: KeyboardEvent, row: T) => {
    if (onRowClick && (event.key === "Enter" || event.key === " ") && event.target === event.currentTarget) {
      event.preventDefault();
      onRowClick(row);
    }
  };

  if (loading && rows.length === 0) {
    return (
      <div className="space-y-2 py-2" aria-busy="true">
        {Array.from({ length: 6 }).map((_, i) => (
          <Skeleton key={i} className="h-12 w-full" />
        ))}
      </div>
    );
  }

  if (rows.length === 0) {
    return <>{empty ?? <EmptyState title="Belum ada data" description="Data yang cocok dengan filter akan muncul di sini." />}</>;
  }

  const primary = columns.find((c) => c.primary) ?? columns[0];
  const rest = columns.filter((c) => c !== primary && !c.hideOnMobile);

  return (
    <div className={cn("relative", loading && "opacity-60 transition-opacity")}>
      {/* Tabel (tablet & desktop) */}
      <div className="hidden overflow-x-auto scrollbar-thin md:block">
        <table className="w-full border-separate border-spacing-0 text-sm">
          {caption ? <caption className="sr-only">{caption}</caption> : null}
          <thead>
            <tr>
              {selectable ? (
                <th scope="col" className="w-10 border-b border-line bg-stone-50/80 py-2.5 pl-4 text-left first:rounded-tl-lg">
                  <input type="checkbox" className="size-4 accent-brand-500" checked={allSelected} onChange={toggleAll} aria-label="Pilih semua baris" />
                </th>
              ) : null}
              {columns.map((column) => {
                const active = sort && column.sortKey && sort.key === column.sortKey;
                return (
                  <th
                    key={column.key}
                    scope="col"
                    style={column.width ? { width: column.width } : undefined}
                    aria-sort={active ? (sort.direction === "asc" ? "ascending" : "descending") : undefined}
                    className={cn(
                      "border-b border-line bg-stone-50/80 px-3 py-2.5 text-xs font-medium whitespace-nowrap text-stone-500 first:pl-4 last:pr-4",
                      column.align === "right" && "text-right",
                      column.align === "center" && "text-center",
                      column.headerClassName,
                    )}
                  >
                    {column.sortKey && onSortChange ? (
                      <button
                        type="button"
                        className={cn("inline-flex items-center gap-1 hover:text-ink", active && "text-ink")}
                        onClick={() =>
                          onSortChange({ key: column.sortKey!, direction: active && sort.direction === "asc" ? "desc" : "asc" })
                        }
                      >
                        {column.header}
                        {active ? (
                          sort.direction === "asc" ? <Icons.arrowUp className="size-3.5" /> : <Icons.arrowDown className="size-3.5" />
                        ) : (
                          <Icons.sort className="size-3.5 opacity-40" />
                        )}
                      </button>
                    ) : (
                      column.header
                    )}
                  </th>
                );
              })}
            </tr>
          </thead>
          <tbody>
            {rows.map((row, index) => {
              const key = rowKey(row);
              const isActive = activeKey !== undefined && activeKey !== null && key === activeKey;
              const isSelected = selectedSet.has(key);
              return (
                <tr
                  key={key}
                  tabIndex={onRowClick ? 0 : undefined}
                  onClick={onRowClick ? () => onRowClick(row) : undefined}
                  onKeyDown={(e) => onKey(e, row)}
                  aria-selected={selectable ? isSelected : isActive || undefined}
                  className={cn(
                    "group transition-colors",
                    onRowClick && "cursor-pointer hover:bg-stone-50 focus-visible:bg-stone-50 focus-visible:outline-none",
                    (isActive || isSelected) && "bg-brand-50/70 hover:bg-brand-50",
                    rowClassName?.(row),
                  )}
                >
                  {selectable ? (
                    <td className={cn("border-b border-line/70 pl-4", dense ? "py-2" : "py-3")} onClick={(e) => e.stopPropagation()}>
                      <input type="checkbox" className="size-4 accent-brand-500" checked={isSelected} onChange={() => toggle(key)} aria-label="Pilih baris" />
                    </td>
                  ) : null}
                  {columns.map((column) => (
                    <td
                      key={column.key}
                      className={cn(
                        "border-b border-line/70 px-3 align-middle first:pl-4 last:pr-4",
                        dense ? "py-2" : "py-3",
                        column.align === "right" && "text-right tabular",
                        column.align === "center" && "text-center",
                        column.className,
                      )}
                    >
                      {column.cell(row, index)}
                    </td>
                  ))}
                </tr>
              );
            })}
          </tbody>
          {footer ? <tfoot>{footer}</tfoot> : null}
        </table>
      </div>

      {/* Kartu (HP) */}
      <ul className="divide-y divide-line md:hidden" aria-label={caption}>
        {rows.map((row, index) => {
          const key = rowKey(row);
          const isActive = activeKey !== undefined && activeKey !== null && key === activeKey;
          const isSelected = selectedSet.has(key);
          return (
            <li key={key} className={cn("relative", (isActive || isSelected) && "bg-brand-50/70")}>
              <div
                role={onRowClick ? "button" : undefined}
                tabIndex={onRowClick ? 0 : undefined}
                onClick={onRowClick ? () => onRowClick(row) : undefined}
                onKeyDown={(e) => onKey(e, row)}
                className={cn("flex gap-3 px-4 py-3.5", onRowClick && "cursor-pointer active:bg-stone-50")}
              >
                {selectable ? (
                  <span onClick={(e) => e.stopPropagation()} className="pt-0.5">
                    <input type="checkbox" className="size-4 accent-brand-500" checked={isSelected} onChange={() => toggle(key)} aria-label="Pilih baris" />
                  </span>
                ) : null}
                <div className="min-w-0 flex-1">
                  {mobileCard ? (
                    mobileCard(row)
                  ) : (
                    <>
                      <div className="min-w-0">{primary.cell(row, index)}</div>
                      {rest.length ? (
                        <dl className="mt-2 grid grid-cols-2 gap-x-4 gap-y-1.5">
                          {rest.map((column) => (
                            <div key={column.key} className="min-w-0">
                              <dt className="text-[11px] text-stone-500">{column.mobileLabel ?? column.header}</dt>
                              <dd className="mt-0.5 min-w-0 text-[13px] text-ink">{column.cell(row, index)}</dd>
                            </div>
                          ))}
                        </dl>
                      ) : null}
                    </>
                  )}
                </div>
                {onRowClick ? <Icons.chevronRight className="mt-1 size-4 shrink-0 text-stone-400" aria-hidden="true" /> : null}
              </div>
            </li>
          );
        })}
      </ul>
    </div>
  );
}
