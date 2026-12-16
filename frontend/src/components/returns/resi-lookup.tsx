"use client";

import { useEffect, useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { ApiError, getJson } from "@/lib/api";
import { cn } from "@/lib/utils";

/** Jawaban /admin/imports/lookup (ShipmentOrderResolver::toPayload). */
export interface ResiOrder {
  found: boolean;
  tracking_number: string;
  order_number: string | null;
  marketplace: string | null;
  store_name: string | null;
  buyer_name: string | null;
  matched: boolean;
  items: Array<{ sku: string; product_id: number | null; product_name: string | null; quantity: number; matched: boolean; is_bundle?: boolean }>;
}

type State = { kind: "idle" } | { kind: "searching" } | { kind: "found"; order: ResiOrder } | { kind: "missing" } | { kind: "error"; message: string };

/**
 * Pencarian nomor resi ke data import (admin/partials/resi-lookup.blade.php), salinan lokal untuk form retur.
 * Mulai mencari 0,5 detik setelah berhenti mengetik, minimal 5 karakter.
 */
export function ResiLookup({ tracking, onApply }: { tracking: string; onApply: (rows: Array<{ product_id: number; quantity: number; note: string }>) => void }) {
  const [state, setState] = useState<State>({ kind: "idle" });

  useEffect(() => {
    const code = tracking.trim();
    if (code.length < 5) {
      setState({ kind: "idle" });
      return;
    }
    let cancelled = false;
    const timer = setTimeout(async () => {
      setState({ kind: "searching" });
      try {
        const order = await getJson<ResiOrder>("/admin/imports/lookup", { resi: code });
        if (!cancelled) setState({ kind: "found", order });
      } catch (error) {
        if (cancelled) return;
        if (error instanceof ApiError && error.status === 404) setState({ kind: "missing" });
        else setState({ kind: "error", message: error instanceof ApiError && error.status >= 500 ? "Gagal menghubungi server." : ((error as Error).message ?? "Gagal menghubungi server.") });
      }
    }, 500);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [tracking]);

  if (state.kind === "idle") return null;

  if (state.kind === "searching") {
    return (
      <p role="status" className="mt-3 flex items-center gap-2 rounded-xl bg-stone-50 p-3 text-[11px] text-stone-500">
        <Icons.spinner className="size-3 animate-spin" aria-hidden="true" /> Mencari resi di data import…
      </p>
    );
  }

  if (state.kind === "missing") {
    return (
      <p role="status" className="mt-3 flex items-start gap-2 rounded-xl bg-stone-50 p-3 text-[11px] leading-relaxed text-stone-500">
        <Icons.info className="mt-px size-3.5 shrink-0 text-stone-300" aria-hidden="true" />
        Resi ini belum ada di data import TikTok. Baris barang silakan diisi manual di bawah.
      </p>
    );
  }

  if (state.kind === "error") {
    return (
      <p role="alert" className="mt-3 flex items-start gap-2 rounded-xl bg-red-50 p-3 text-[11px] text-red-700 ring-1 ring-inset ring-red-200">
        <Icons.circleX className="mt-px size-3.5 shrink-0" aria-hidden="true" />
        {state.message}
      </p>
    );
  }

  const { order } = state;
  const unmatched = order.items.filter((item) => !item.matched).map((item) => item.sku);

  return (
    <div role="status" className="mt-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
      <div className="flex items-start gap-2.5">
        <Icons.circleCheck className="mt-0.5 size-4 shrink-0 text-emerald-600" aria-hidden="true" />
        <div className="min-w-0 flex-1">
          <p className="text-xs font-semibold text-emerald-900">
            Resi ditemukan di data import <span className="font-normal">{order.order_number ? `· ${order.order_number}` : ""}</span>
          </p>
          <p className="mt-0.5 text-[11px] text-emerald-800">{[order.marketplace, order.store_name, order.buyer_name].filter(Boolean).join(" · ")}</p>
          <div className="mt-2.5 space-y-1">
            {order.items.map((item) => (
              <div key={item.sku} className={cn("flex flex-wrap items-center gap-1.5 rounded-lg bg-white px-2 py-1.5 ring-1 ring-inset", item.matched ? "ring-emerald-200" : "ring-red-200")}>
                <span
                  className={cn(
                    "inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset",
                    item.matched ? "bg-stone-100 text-stone-800 ring-stone-200" : "bg-red-50 text-red-700 ring-red-200",
                  )}
                >
                  <span className="opacity-50">SKU</span> {item.sku}
                </span>
                <span className="min-w-0 flex-1 truncate text-[11px] text-stone-600">{item.product_name}</span>
                <span className="shrink-0 text-[11px] font-semibold text-ink">{item.quantity}×</span>
              </div>
            ))}
          </div>
          {!order.matched ? (
            <p className="mt-2 text-[11px] font-medium text-red-700">
              SKU berikut belum terdaftar di master barang: <span className="font-mono">{unmatched.join(", ")}</span>. Daftarkan dulu agar barangnya bisa ditarik otomatis.
            </p>
          ) : (
            <Button
              type="button"
              variant="primary"
              size="sm"
              className="mt-2.5"
              onClick={() => onApply(order.items.filter((item) => item.product_id).map((item) => ({ product_id: item.product_id as number, quantity: item.quantity, note: item.sku })))}
            >
              <Icons.refresh /> Ambil Barang dari Pesanan Ini
            </Button>
          )}
        </div>
      </div>
    </div>
  );
}
