"use client";

import type { SortState } from "@/components/ui/data-table";
import { useQueryState } from "@/hooks/use-query-state";

/**
 * Urutan kolom seperti <x-ui.sort>: klik pertama memakai arah `first`
 * (desc untuk tanggal/angka), klik berikutnya membalik. `prefix` dipakai
 * untuk daftar ber-pageName (mis. sku_sort, sku_dir, halaman ?sku=).
 */
export function useSort(defaults: [string, "asc" | "desc"], firstDesc: string[] = [], prefix?: string) {
  const { get, update } = useQueryState();
  const sortParam = prefix ? `${prefix}_sort` : "sort";
  const dirParam = prefix ? `${prefix}_dir` : "dir";
  const requested = get(sortParam);
  const sort: SortState = requested
    ? { key: requested, direction: get(dirParam) === "desc" ? "desc" : get(dirParam) === "asc" ? "asc" : firstDesc.includes(requested) ? "desc" : "asc" }
    : { key: defaults[0], direction: defaults[1] };

  const onSortChange = (next: SortState) => {
    const direction = next.key === sort.key ? (sort.direction === "asc" ? "desc" : "asc") : firstDesc.includes(next.key) ? "desc" : "asc";
    update({ [sortParam]: next.key, [dirParam]: direction, ...(prefix ? { [prefix]: null } : {}) });
  };

  return { sort, onSortChange };
}
