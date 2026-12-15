"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { toast } from "sonner";
import { ApiError, send, type ActionResult } from "@/lib/api";
import { showFlash } from "@/lib/flash";
import { APP_BASE, adminToApp, linkHref } from "@/lib/routes";

export interface ActionInput {
  method?: "POST" | "PUT" | "PATCH" | "DELETE";
  path: string;
  body?: unknown;
}

export interface ActionOptions {
  /** Ikuti redirect dari Laravel (default: true). */
  followRedirect?: boolean;
  /** Toast galat otomatis untuk selain 422 (default: true). */
  toastErrors?: boolean;
  onSuccess?: (result: ActionResult) => void;
  onError?: (error: ApiError) => void;
}

/**
 * Kirim form/tombol ke controller admin, lalu:
 *  - tampilkan pesan flash (berhasil/gagal);
 *  - muat ulang data halaman yang sedang terbuka;
 *  - pindah halaman bila Laravel mengarahkan ke halaman lain.
 * Galat validasi (422) dikembalikan lewat `error.errors` untuk form.
 */
export function useAdminAction(options: ActionOptions = {}) {
  const queryClient = useQueryClient();
  const router = useRouter();

  return useMutation<ActionResult, ApiError, ActionInput>({
    mutationFn: ({ method = "POST", path, body }) => send(method, path, body),
    onSuccess: async (result) => {
      showFlash(result.flash);
      await queryClient.invalidateQueries({ queryKey: ["admin"] });
      await queryClient.invalidateQueries({ queryKey: ["session"] });

      if (options.followRedirect !== false && typeof result.redirect === "string") {
        followRedirect(result.redirect, router.push);
      }
      options.onSuccess?.(result);
    },
    onError: (error) => {
      if (error.isValidation) {
        showFlash((error.body as { flash?: Record<string, string> } | null)?.flash);
        if (!Object.keys(error.errors).length || options.toastErrors === false) {
          if (!Object.keys(error.errors).length) toast.error(error.message);
        }
      } else if (options.toastErrors !== false && error.status !== 401) {
        toast.error(error.message);
      }
      options.onError?.(error);
    },
  });
}

/** Pindah ke tujuan redirect Laravel. Halaman yang sama → cukup muat ulang data. */
export function followRedirect(target: string, push: (href: string) => void) {
  if (/^https?:\/\//.test(target)) {
    const url = new URL(target);
    if (url.origin !== window.location.origin) {
      window.location.assign(target);
      return;
    }
    target = `${url.pathname}${url.search}${url.hash}`;
  }
  // redirect()->back() menunjuk halaman /app yang sedang dibuka (Referer).
  const app = target === APP_BASE || target.startsWith(`${APP_BASE}/`) || target.startsWith(`${APP_BASE}?`) ? target : adminToApp(target);
  if (app === null) {
    // Halaman di luar admin (login, profil Blade, unduhan): buka biasa.
    window.location.assign(target);
    return;
  }
  const current = `${window.location.pathname}${window.location.search}`;
  if (app === current) {
    return;
  }
  push(linkHref(app));
}
