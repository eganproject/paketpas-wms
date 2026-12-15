"use client";

import { keepPreviousData, useQuery } from "@tanstack/react-query";
import { useEffect, useRef } from "react";
import { getView, type Query } from "@/lib/api";
import { showFlash } from "@/lib/flash";
import type { ViewResponse } from "@/lib/types";

/**
 * Data satu halaman admin: GET /admin/... dengan header tampilan baru.
 *
 *   const { data, isLoading } = useAdminPage<ProductsIndex>("/admin/products", { search, page });
 *
 * `data` adalah variabel yang dulu dikirim controller ke view Blade.
 */
export function useAdminPage<T>(path: string | null, query?: Query, options: { enabled?: boolean; refetchInterval?: number | false } = {}) {
  const result = useQuery<ViewResponse<T>>({
    queryKey: ["admin", path, query ?? {}],
    queryFn: () => getView<T>(path as string, query),
    enabled: path !== null && (options.enabled ?? true),
    placeholderData: keepPreviousData,
    refetchInterval: options.refetchInterval,
  });

  // Pesan flash yang dikirim bersama halaman (mis. setelah redirect).
  const shown = useRef<unknown>(null);
  useEffect(() => {
    const flash = result.data?.flash;
    if (flash && shown.current !== result.data && Object.keys(flash).length) {
      shown.current = result.data;
      showFlash(flash);
    }
  }, [result.data]);

  return {
    ...result,
    data: result.data?.data,
    view: result.data?.view,
  };
}
