"use client";

import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { useCallback, useMemo } from "react";

/**
 * Filter halaman disimpan di alamat (?search=..&page=..) supaya bisa
 * dibagikan dan tombol kembali browser tetap jalan. `query` siap diteruskan
 * ke useAdminPage (tanpa `id`, yang menjadi bagian alamat Laravel).
 */
export function useQueryState() {
  const searchParams = useSearchParams();
  const router = useRouter();
  const pathname = usePathname();

  const query = useMemo(() => {
    const out: Record<string, string | string[]> = {};
    searchParams.forEach((value, key) => {
      if (key === "id") return;
      if (key.endsWith("[]")) {
        const k = key;
        out[k] = [...((out[k] as string[]) ?? []), value];
      } else {
        out[key] = value;
      }
    });
    return out;
  }, [searchParams]);

  const get = useCallback((key: string) => searchParams.get(key) ?? "", [searchParams]);

  /** Ubah beberapa filter sekaligus; nilai kosong dihapus; halaman kembali ke 1. */
  const update = useCallback(
    (changes: Record<string, string | number | null | undefined>, { resetPage = true, replace = true } = {}) => {
      const params = new URLSearchParams(searchParams.toString());
      for (const [key, value] of Object.entries(changes)) {
        if (value === null || value === undefined || value === "") params.delete(key);
        else params.set(key, String(value));
      }
      if (resetPage && !("page" in changes)) params.delete("page");
      const qs = params.toString();
      const href = `${pathname}${qs ? `?${qs}` : ""}`;
      if (replace) router.replace(href, { scroll: false });
      else router.push(href, { scroll: false });
    },
    [pathname, router, searchParams],
  );

  return { query: query as Record<string, string>, get, update, searchParams, id: searchParams.get("id") };
}
