"use client";

import { useQuery } from "@tanstack/react-query";
import { createContext, useContext, useMemo, type ReactNode } from "react";
import { getJson } from "@/lib/api";
import type { SessionData } from "@/lib/types";

interface SessionContextValue {
  session: SessionData | undefined;
  isLoading: boolean;
  error: unknown;
  can: (ability: string) => boolean;
  /** Nilai Pengaturan Modul (lihat docs/MODULE-SETTINGS.md); undefined bila modul tertutup. */
  setting: <T = boolean | number | string>(key: string) => T | undefined;
  readOnly: boolean;
}

const SessionContext = createContext<SessionContextValue | null>(null);

export function SessionProvider({ children }: { children: ReactNode }) {
  const query = useQuery({
    queryKey: ["session"],
    queryFn: () => getJson<SessionData>("/admin/frontend/session"),
    staleTime: 60_000,
    refetchInterval: 120_000,
    retry: (count, error) => (error as { status?: number }).status !== 401 && count < 2,
  });

  const value = useMemo<SessionContextValue>(() => {
    const session = query.data;
    const permissions = new Set(session?.permissions ?? []);
    return {
      session,
      isLoading: query.isLoading,
      error: query.error,
      can: (ability: string) => permissions.has(ability),
      setting: <T,>(key: string) => (session?.settings ?? {})[key] as T | undefined,
      readOnly: Boolean(session?.billing?.read_only),
    };
  }, [query.data, query.isLoading, query.error]);

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>;
}

export function useSession() {
  const ctx = useContext(SessionContext);
  if (!ctx) throw new Error("useSession dipakai di luar SessionProvider");
  return ctx;
}

/** Tampilkan anak hanya bila pengguna punya izin (sama seperti @can di Blade). */
export function Can({ ability, children, fallback = null }: { ability: string | string[]; children: ReactNode; fallback?: ReactNode }) {
  const { can } = useSession();
  const abilities = Array.isArray(ability) ? ability : [ability];
  return <>{abilities.some(can) ? children : fallback}</>;
}
