"use client";

import type { ReactNode } from "react";
import { Icons } from "@/components/icons";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

type Tone = "emerald" | "amber" | "rose" | "violet";

const ON: Record<Tone, string> = {
  emerald: "border-emerald-600 bg-emerald-600 text-white",
  amber: "border-amber-600 bg-amber-600 text-white",
  rose: "border-red-600 bg-red-600 text-white",
  violet: "border-violet-600 bg-violet-600 text-white",
};

const SOME: Record<Tone, string> = {
  emerald: "border-emerald-200 bg-emerald-50 text-emerald-700 hover:border-emerald-300",
  amber: "border-amber-200 bg-amber-50 text-amber-700 hover:border-amber-300",
  rose: "border-red-200 bg-red-50 text-red-700 hover:border-red-300",
  violet: "border-violet-200 bg-violet-50 text-violet-700 hover:border-violet-300",
};

/** Penanda yang bisa dinyalakan/dimatikan (Resi Duplikat, Siap dikemas, ...), berwarna bila ada isinya. */
export function ToggleChip({
  active,
  count,
  tone,
  onClick,
  icon,
  hint,
  children,
}: {
  active: boolean;
  count: number;
  tone: Tone;
  onClick: () => void;
  icon?: ReactNode;
  hint?: string;
  children: ReactNode;
}) {
  return (
    <button
      type="button"
      aria-pressed={active}
      title={hint}
      onClick={onClick}
      className={cn(
        "inline-flex h-8 items-center gap-1 rounded-full border px-2.5 text-xs font-medium whitespace-nowrap transition-colors [&_svg]:size-3.5",
        active ? ON[tone] : count ? SOME[tone] : "border-line bg-white text-stone-400 hover:text-stone-600",
      )}
    >
      {icon}
      {children}
      {active ? <Icons.close aria-label="lepas" /> : <span className="opacity-70 tabular">{formatNumber(count)}</span>}
    </button>
  );
}
