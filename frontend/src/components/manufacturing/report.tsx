"use client";

import Link from "next/link";
import type { ReactNode } from "react";
import { Card, CardHeader } from "@/components/ui/card";
import { formatRupiah } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { AccountBalanceRow } from "./types";

/** Satu kelompok akun di laporan keuangan dengan subtotal. */
export function ReportSection({ title, rows, total, totalLabel, empty = "Tidak ada saldo." }: { title: string; rows: AccountBalanceRow[]; total: number; totalLabel: string; empty?: string }) {
  return (
    <Card className="overflow-hidden">
      <CardHeader title={title} />
      <div className="divide-y divide-line text-sm">
        {rows.map((row) => (
          <Link key={row.id} href={`/accounts/detail?id=${row.id}`} className="flex items-center justify-between gap-4 px-4 py-2.5 hover:bg-stone-50 sm:px-5">
            <span>
              <span className="font-mono text-xs text-stone-500">{row.code}</span> <span className="text-ink">{row.name}</span>
            </span>
            <span className={cn("tabular", row.balance < 0 && "text-red-600")}>{formatRupiah(row.balance)}</span>
          </Link>
        ))}
        {!rows.length ? <p className="px-5 py-3 text-stone-500">{empty}</p> : null}
        <div className="flex items-center justify-between gap-4 bg-stone-50 px-4 py-2.5 font-semibold text-ink sm:px-5">
          <span>{totalLabel}</span>
          <span className="tabular">{formatRupiah(total)}</span>
        </div>
      </div>
    </Card>
  );
}

export function ReportTotal({ label, value, tone }: { label: ReactNode; value: number; tone?: "auto" }) {
  return (
    <div className="flex items-center justify-between gap-4 rounded-xl border border-line bg-white px-4 py-3 text-base font-semibold sm:px-5">
      <span>{label}</span>
      <span className={cn("tabular", tone === "auto" && (value < 0 ? "text-red-600" : "text-emerald-700"))}>{formatRupiah(value)}</span>
    </div>
  );
}
