"use client";

import { useEffect } from "react";
import { useRouter } from "next/navigation";
import { useQuery } from "@tanstack/react-query";
import { getView } from "@/lib/api";
import { showFlash } from "@/lib/flash";
import { linkHref } from "@/lib/routes";
import type { Flash, ViewResponse } from "@/lib/types";

type MaybeRedirect<T> = ViewResponse<T> & { redirect?: string };

/**
 * Seperti useAdminPage, tetapi juga mengikuti jawaban redirect untuk GET.
 *
 * Halaman ubah dokumen dan panel scan dijawab Laravel dengan redirect plus
 * pesan galat bila dokumennya tidak bisa dibuka (sudah diajukan, bukan
 * pesanan marketplace). useAdminPage tidak membaca jawaban itu, jadi
 * halamannya akan tertahan di kerangka muat.
 */
export function useRedirectingPage<T>(path: string | null) {
  const router = useRouter();
  const result = useQuery<MaybeRedirect<T>>({
    queryKey: ["admin", path, {}],
    queryFn: () => getView<T>(path as string) as Promise<MaybeRedirect<T>>,
    enabled: path !== null,
  });

  const target = result.data?.redirect;
  const flash = result.data?.flash as Flash | undefined;

  useEffect(() => {
    if (typeof target !== "string") return;
    showFlash(flash);
    router.replace(linkHref(target));
  }, [target, flash, router]);

  return {
    data: typeof target === "string" ? undefined : result.data?.data,
    error: result.error,
    isLoading: result.isLoading,
    refetch: result.refetch,
    redirecting: typeof target === "string",
  };
}
