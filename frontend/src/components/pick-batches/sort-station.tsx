"use client";

/**
 * Stasiun sortir picking gelombang: scan barang dari troli, layar menyebut
 * nomor slot pesanan yang membutuhkannya (slot kecil = paling mendesak).
 * Slot yang lengkap langsung siap discan resinya di QC Kemas.
 */

import { useCallback, useEffect, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { CameraScanner } from "@/components/outbounds/camera-scanner";
import { cameraState, scanError, signal, timestamp } from "@/components/outbounds/scan-feedback";
import { ProgressBar, ScanFeedback, ScanHistory, ScanInput, type HistoryEntry } from "@/components/outbounds/scan-input";
import { Alert } from "@/components/ui/feedback";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { useAdminAction } from "@/hooks/use-admin-action";
import { request } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import { percent, type BatchOrder, type BatchState } from "./types";

interface SortReply {
  slot: number;
  tracking_number: string | null;
  message: string;
  order_complete: boolean;
  batch_done: boolean;
  state: BatchState;
}

export function SortStation({ initial }: { initial: BatchState }) {
  const queryClient = useQueryClient();
  const confirm = useConfirm();
  const finish = useAdminAction();
  const [state, setState] = useState<BatchState>(initial);
  const [code, setCode] = useState("");
  const [quantity, setQuantity] = useState("1");
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState<{ type: "success" | "error"; message: string } | null>(null);
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const [last, setLast] = useState<{ slot: number; resi: string | null; complete: boolean } | null>(null);
  const input = useRef<HTMLInputElement>(null);
  const batch = state.batch;
  const progress = state.progress;
  const done = batch.status !== "sorting";

  const focusInput = useCallback(() => {
    if (cameraState.open) return;
    requestAnimationFrame(() => input.current?.focus());
  }, []);

  useEffect(() => {
    focusInput();
  }, [focusInput]);

  const report = (type: "success" | "error", message: string, scanned: string) => {
    setFeedback({ type, message });
    setHistory((entries) => [{ id: Date.now() + Math.random(), type, message, code: scanned, at: timestamp() }, ...entries].slice(0, 6));
  };

  const scan = async (raw: string) => {
    const scanned = raw.trim();
    if (!scanned || busy) return;
    setBusy(true);
    setCode("");
    try {
      const qty = state.settings.allow_quantity ? Math.max(1, Number(quantity) || 1) : 1;
      const reply = await request<SortReply>("POST", `/admin/pick-batches/${batch.id}/sort/scan`, { code: scanned, quantity: qty });
      setState(reply.state);
      setQuantity("1");
      setLast({ slot: reply.slot, resi: reply.tracking_number, complete: reply.order_complete });
      report("success", reply.message, scanned);
      signal(reply.order_complete ? "complete" : "item");
      if (reply.batch_done) void queryClient.invalidateQueries({ queryKey: ["admin"] });
    } catch (error) {
      report("error", scanError(error), scanned);
      signal("error");
    } finally {
      setBusy(false);
      focusInput();
    }
  };

  const finishBatch = async () => {
    const open = state.orders.filter((o) => !o.sorted && !o.cancelled && !o.shipped).length;
    const leftover = state.leftovers.reduce((sum, row) => sum + row.quantity, 0);
    const parts = [
      open ? `${open} pesanan belum lengkap tersortir; pesanan itu kembali dikemas biasa lewat QC Kemas atau bisa masuk gelombang lain.` : null,
      leftover ? `${leftover} unit sisa di meja sortir harus dikembalikan ke rak.` : null,
    ].filter(Boolean);
    if (parts.length && !(await confirm({ title: "Selesaikan gelombang?", description: parts.join(" "), confirmLabel: "Selesaikan" }))) return;
    finish.mutate({ method: "POST", path: `/admin/pick-batches/${batch.id}/finish` });
  };

  return (
    <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_22rem]">
      <div className="space-y-4">
        <section className="rounded-xl border border-line bg-white p-4" aria-label="Kemajuan sortir">
          <div className="mb-2 flex items-baseline justify-between gap-2 text-sm">
            <span className="text-stone-600">
              <span className="font-semibold text-ink tabular">{formatNumber(progress.orders_sorted)}</span> / {formatNumber(progress.orders)} pesanan lengkap
            </span>
            <span className="text-xs text-stone-400 tabular">
              {formatNumber(progress.sorted)}/{formatNumber(progress.sort_quantity)} unit
            </span>
          </div>
          <ProgressBar value={percent(progress.sorted, progress.sort_quantity)} done={done} label="Kemajuan sortir" />
        </section>

        {done ? (
          <Alert tone="success" title="Gelombang selesai">
            Pesanan yang lengkap tersortir tinggal discan resinya di QC Kemas.
          </Alert>
        ) : (
          <section className="rounded-xl border border-line bg-white p-4">
            <div className={cn("mb-4 flex h-36 flex-col items-center justify-center rounded-xl", last ? (last.complete ? "bg-emerald-600 text-white" : "bg-ink text-white") : "bg-stone-100 text-stone-400")} aria-live="polite">
              {last ? (
                <>
                  <p className="text-xs uppercase tracking-widest opacity-70">Masukkan ke slot</p>
                  <p className="font-mono text-6xl font-bold leading-none">{last.slot}</p>
                  <p className="mt-1 font-mono text-xs opacity-80">
                    {last.resi}
                    {last.complete ? " · lengkap ✓" : ""}
                  </p>
                </>
              ) : (
                <p className="text-sm">Scan barang dari troli, nomor slotnya tampil di sini.</p>
              )}
            </div>
            <ScanInput
              ref={input}
              value={code}
              onChange={setCode}
              onSubmit={() => scan(code)}
              busy={busy}
              label="Scan barang untuk disortir"
              placeholder="Scan barcode/SKU barang…"
              buttonLabel="Sortir"
              before={<CameraScanner onCode={(scanned) => scan(scanned)} onClose={focusInput} title="Scan barang" hint={last ? `Terakhir: slot ${last.slot}` : undefined} feedback={feedback} />}
            />
            {state.settings.allow_quantity ? (
              <label className="mt-3 flex items-center gap-2 text-sm text-stone-600">
                Jumlah sekali scan
                <input type="number" inputMode="numeric" min={1} value={quantity} onChange={(e) => setQuantity(e.target.value)} className="h-9 w-20 rounded-md border border-line px-2 text-sm tabular" aria-label="Jumlah sekali scan" />
              </label>
            ) : null}
            <ScanFeedback feedback={feedback} />
          </section>
        )}

        <SlotGrid orders={state.orders} active={last?.slot ?? null} />
      </div>

      <aside className="space-y-4">
        {state.leftovers.length ? (
          <section className="rounded-xl border border-amber-200 bg-amber-50 p-4" aria-label="Sisa di meja sortir">
            <h2 className="text-sm font-semibold text-amber-900">Sisa, kembalikan ke rak</h2>
            <ul className="mt-2 space-y-1 text-xs text-amber-900">
              {state.leftovers.map((row) => (
                <li key={row.product_id} className="flex justify-between gap-2">
                  <span className="truncate font-mono">
                    {row.sku}
                    {row.locations ? <span className="text-amber-700"> → {row.locations}</span> : null}
                  </span>
                  <span className="shrink-0 font-semibold tabular">
                    {row.quantity} {row.unit}
                  </span>
                </li>
              ))}
            </ul>
            <p className="mt-2 text-[11px] text-amber-800">Tidak dibutuhkan slot mana pun (pesanan batal atau sudah ditutup).</p>
          </section>
        ) : null}
        <ScanHistory entries={history} />
        {!done ? (
          <Can ability="pick-batches.pick">
            <Button variant="secondary" className="w-full" onClick={finishBatch} loading={finish.isPending}>
              <Icons.check /> Selesaikan gelombang
            </Button>
          </Can>
        ) : null}
      </aside>
    </div>
  );
}

/** Kotak slot per pesanan: hijau lengkap, kuning sebagian, merah batal. */
export function SlotGrid({ orders, active }: { orders: BatchOrder[]; active?: number | null }) {
  return (
    <section className="rounded-xl border border-line bg-white p-4" aria-label="Slot pesanan">
      <h2 className="mb-3 text-sm font-semibold text-ink">Slot pesanan</h2>
      <ul className="grid grid-cols-3 gap-2 sm:grid-cols-4 xl:grid-cols-6">
        {orders.map((order) => {
          const tone = order.cancelled
            ? "border-red-200 bg-red-50 text-red-700"
            : order.sorted
              ? "border-emerald-200 bg-emerald-50 text-emerald-800"
              : order.sorted_units > 0
                ? "border-amber-200 bg-amber-50 text-amber-900"
                : "border-line bg-white text-stone-600";
          return (
            <li
              key={order.id}
              className={cn("rounded-lg border p-2 text-center", tone, active === order.slot && "ring-2 ring-ink")}
              title={order.lines.map((l) => `${l.sku} ${l.sorted_quantity}/${l.quantity}`).join(", ")}
            >
              <p className="font-mono text-xl font-bold leading-tight">{order.slot}</p>
              <p className="truncate font-mono text-[10px]">{order.tracking_number}</p>
              <p className="text-[11px] tabular">
                {order.cancelled ? "Batal" : order.shipped ? "Terkirim" : order.sorted ? "Lengkap" : `${order.sorted_units}/${order.units}`}
              </p>
            </li>
          );
        })}
      </ul>
    </section>
  );
}
