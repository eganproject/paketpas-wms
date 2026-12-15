"use client";

import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { Icons } from "@/components/icons";
import { DropdownMenu } from "@/components/ui/dropdown";
import { request } from "@/lib/api";
import { APP_BASE, bladeUrl } from "@/lib/routes";
import type { SessionData } from "@/lib/types";

export function UserMenu({ session }: { session: SessionData | undefined }) {
  const pathname = usePathname();
  const router = useRouter();
  const searchParams = useSearchParams();
  const user = session?.user;

  const logout = async () => {
    try {
      await request("POST", "/logout");
    } catch {
      // Sesi mungkin sudah habis; tetap ke halaman masuk.
    }
    window.location.assign("/login");
  };

  return (
    <DropdownMenu
      align="start"
      trigger={
        <button type="button" className="flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left hover:bg-stone-200/50" aria-label="Menu akun">
          <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-500 text-[13px] font-semibold text-ink">{user?.initials ?? "…"}</span>
          <span className="min-w-0 flex-1">
            <span className="block truncate text-sm font-semibold text-ink">{user?.name ?? "Memuat…"}</span>
            <span className="block truncate text-xs text-stone-500">{user?.is_platform_admin ? "Admin platform" : (user?.role ?? "")}</span>
          </span>
          <Icons.more className="size-4 text-stone-400" aria-hidden="true" />
        </button>
      }
      items={[
        { label: "Profil saya", icon: <Icons.userRound />, onSelect: () => router.push("/profile") },
        {
          label: "Buka tampilan lama",
          icon: <Icons.external />,
          onSelect: () => window.location.assign(bladeUrl(`${APP_BASE}${pathname === "/" ? "" : pathname}`, searchParams.toString())),
        },
        { label: "Keluar", icon: <Icons.logout />, onSelect: logout, danger: true, separatorBefore: true },
      ]}
    />
  );
}
