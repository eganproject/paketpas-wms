"use client";

import Link from "next/link";
import { linkHref } from "@/lib/routes";
import { cn } from "@/lib/utils";
import { navAppPath, type ActiveNav } from "./nav-utils";

/**
 * Tab di atas halaman untuk menu yang dibagi tab (mis. Pesanan: Daftar
 * Pesanan · Packing List · Penjualan Manual). Hanya di halaman utama tab.
 */
export function PageTabs({ active, currentAppPath }: { active: ActiveNav; currentAppPath: string }) {
  const { item, tab } = active;
  if (!item || !tab || item.tabs.length < 2 || navAppPath(tab.href) !== currentAppPath) return null;

  return (
    <nav aria-label={item.label} className="-mx-1 mb-5 flex gap-1 overflow-x-auto border-b border-line px-1 scrollbar-thin">
      {item.tabs.map((t) => {
        const current = t === tab;
        return (
          <Link
            key={t.href}
            href={linkHref(t.href)}
            aria-current={current ? "page" : undefined}
            className={cn(
              "relative shrink-0 px-2.5 py-2.5 text-sm font-medium transition-colors",
              current ? "text-ink after:absolute after:inset-x-1 after:-bottom-px after:h-0.5 after:rounded-full after:bg-ink" : "text-stone-500 hover:text-ink",
            )}
          >
            {t.label}
            {t.badge ? <span className="ml-1.5 rounded bg-brand-100 px-1.5 text-[11px] font-semibold text-brand-700">{t.badge}</span> : null}
          </Link>
        );
      })}
    </nav>
  );
}
