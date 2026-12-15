"use client";

import { Icons } from "@/components/icons";
import { formatNumber } from "@/lib/format";
import type { PaginationMeta } from "@/lib/types";
import { Button } from "./button";

export function Pagination({ meta, onPageChange, label = "data" }: { meta: PaginationMeta | undefined; onPageChange: (page: number) => void; label?: string }) {
  if (!meta) return null;
  const last = meta.last_page ?? (meta.has_more ? meta.current_page + 1 : meta.current_page);
  if (last <= 1 && meta.current_page <= 1) {
    return meta.total ? <p className="px-4 py-3 text-xs text-stone-500">{formatNumber(meta.total)} {label}</p> : null;
  }
  const page = meta.current_page;
  return (
    <nav className="flex flex-wrap items-center justify-between gap-3 px-4 py-3" aria-label={label === "data" ? "Halaman" : `Halaman ${label}`}>
      <p className="text-xs text-stone-500">
        {meta.from !== null && meta.to !== null ? (
          <>
            {formatNumber(meta.from)}–{formatNumber(meta.to)}
            {meta.total !== undefined ? ` dari ${formatNumber(meta.total)}` : ""} {label}
          </>
        ) : null}
      </p>
      <div className="flex items-center gap-1">
        <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => onPageChange(page - 1)} aria-label="Halaman sebelumnya">
          <Icons.chevronLeft />
          <span className="hidden sm:inline">Sebelumnya</span>
        </Button>
        <span className="px-2 text-xs tabular text-stone-600">
          {page}
          {meta.last_page ? ` / ${meta.last_page}` : ""}
        </span>
        <Button size="sm" variant="secondary" disabled={page >= last} onClick={() => onPageChange(page + 1)} aria-label="Halaman berikutnya">
          <span className="hidden sm:inline">Berikutnya</span>
          <Icons.chevronRight />
        </Button>
      </div>
    </nav>
  );
}
