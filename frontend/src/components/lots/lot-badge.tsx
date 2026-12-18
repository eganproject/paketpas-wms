"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { formatDate } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { ExpiryStatus } from "./types";

const TONE: Record<string, string> = {
  expired: "bg-red-50 text-red-800 ring-red-200",
  near: "bg-amber-50 text-amber-800 ring-amber-200",
  ok: "bg-emerald-50 text-emerald-800 ring-emerald-200",
  none: "bg-stone-100 text-stone-700 ring-stone-200",
};

function statusOf(expiry: string | null | undefined, nearDays = 30): ExpiryStatus {
  if (!expiry) return "none";
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const date = new Date(`${String(expiry).slice(0, 10)}T00:00:00`);
  const days = Math.round((date.getTime() - today.getTime()) / 86400000);
  if (days <= 0) return "expired";
  return days <= nearDays ? "near" : "ok";
}

/** Kode batch + tanggal kedaluwarsa, berwarna menurut status kedaluwarsanya. */
export function LotBadge({
  code,
  expiry,
  status,
  href,
  className,
}: {
  code: string;
  expiry?: string | null;
  status?: ExpiryStatus | string;
  href?: string;
  className?: string;
}) {
  const tone = TONE[status ?? statusOf(expiry)] ?? TONE.none;
  const body = (
    <>
      <Icons.tag className="size-3" aria-hidden="true" />
      <span>{code}</span>
      {expiry ? <span className="font-sans font-normal opacity-80">· exp {formatDate(expiry)}</span> : null}
    </>
  );
  const classes = cn("inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset", tone, className);

  return href ? (
    <Link href={href} className={classes} title="Batch">
      {body}
    </Link>
  ) : (
    <span className={classes} title="Batch">
      {body}
    </span>
  );
}
