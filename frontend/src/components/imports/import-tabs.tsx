"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

/** Tab Data Resi · Riwayat Import (partial imports/tabs). */
export function ImportTabs({ current, batchCount }: { current: "index" | "batches"; batchCount?: number | null }) {
  const tabs = [
    { key: "index", label: "Data Resi", href: "/imports", icon: Icons.clipboard, hint: "Setiap resi hasil import beserta barang, ekspedisi, dan kecocokan SKU-nya dengan master barang.", count: null },
    { key: "batches", label: "Riwayat Import", href: "/imports/batches", icon: Icons.history, hint: "Daftar berkas TikTok Shop dan Shopee yang pernah diunggah. Menghapus satu berkas ikut menghapus seluruh resinya.", count: batchCount ?? null },
  ] as const;
  return (
    <nav aria-label="Bagian Import Resi" className="-mx-1 flex gap-1 overflow-x-auto border-b border-line px-1 scrollbar-thin">
      {tabs.map((tab) => {
        const active = tab.key === current;
        return (
          <Link
            key={tab.key}
            href={tab.href}
            title={tab.hint}
            aria-current={active ? "page" : undefined}
            className={cn(
              "relative inline-flex shrink-0 items-center gap-1.5 px-2.5 py-2.5 text-sm font-medium transition-colors",
              active ? "text-ink after:absolute after:inset-x-1 after:-bottom-px after:h-0.5 after:rounded-full after:bg-brand-500" : "text-stone-500 hover:text-ink",
            )}
          >
            <tab.icon className="size-4" aria-hidden="true" />
            {tab.label}
            {tab.count !== null ? <span className="text-xs text-stone-400">{formatNumber(tab.count)}</span> : null}
          </Link>
        );
      })}
    </nav>
  );
}
