"use client";

/**
 * Stasiun ambil picking gelombang (HP): kartu "ambil berikutnya" urut jalur
 * rak, satu kolom scan untuk label lokasi maupun barang. Pemindai fisik
 * bekerja seperti papan ketik (kode + Enter); kamera HP lewat tombol kamera.
 */

import Link from "next/link";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { ProductThumb } from "@/components/domain/product";
import { CameraScanner } from "@/components/outbounds/camera-scanner";
import { cameraState, scanError, signal, timestamp } from "@/components/outbounds/scan-feedback";
import { ProgressBar, ScanFeedback, ScanHistory, ScanInput, type HistoryEntry } from "@/components/outbounds/scan-input";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { useAdminAction } from "@/hooks/use-admin-action";
import { request } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import { percent, type BatchState, type PickItem } from "./types";

interface ScanReply {
  type: "location" | "item";
  message: string;
  location?: { id: number; code: string };
  completed?: boolean;
  batch_picked?: boolean;
  item_id?: number | null;
  state?: BatchState;
}

export function PickStation({ initial }: { initial: BatchState }) {
  const confirm = useConfirm();
  const finish = useAdminAction();
  const [state, setState] = useState<BatchState>(initial);
  const [code, setCode] = useState("");
  const [quantity, setQuantity] = useState("1");
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState<{ type: "success" | "error"; message: string } | null>(null);
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const [location, setLocation] = useState<{ id: number; code: string } | null>(null);
  const [skipped, setSkipped] = useState<number[]>([]);
  const input = useRef<HTMLInputElement>(null);
  const batch = state.batch;
  const base = `/admin/pick-batches/${batch.id}/pick`;
  const progress = state.progress;
  const doneUnits = progress.picked + progress.short;
  const allDone = batch.status !== "picking" || (progress.quantity > 0 && doneUnits >= progress.quantity);

  const focusInput = useCallback(() => {
    if (cameraState.open) return;
    requestAnimationFrame(() => input.current?.focus());
  }, []);

  useEffect(() => {
    focusInput();
  }, [focusInput]);

  const open = state.items.filter((item) => item.remaining > 0);
  // Rak tempat picker berdiri didahulukan, lalu urutan jalur; yang dilewati di belakang.
  const next = useMemo(() => {
    const rest = state.items.filter((item) => item.remaining > 0);
    const here = location ? rest.find((item) => item.location_id === location.id) : undefined;
    return here ?? rest.find((item) => !skipped.includes(item.id)) ?? rest[0] ?? null;
  }, [state.items, location, skipped]);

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
      const reply = await request<ScanReply>("POST", `${base}/scan`, { code: scanned, quantity: qty, location_id: location?.id ?? null });
      if (reply.state) setState(reply.state);
      setQuantity("1");
      if (reply.type === "location" && reply.location) {
        setLocation(reply.location);
        report("success", reply.message, scanned);
        signal("resi");
      } else {
        report("success", reply.message, scanned);
        signal(reply.batch_picked ? "complete" : "item");
      }
    } catch (error) {
      report("error", scanError(error), scanned);
      signal("error");
    } finally {
      setBusy(false);
      focusInput();
    }
  };

  const short = async (item: PickItem, amount: number) => {
    try {
      const reply = await request<{ message: string; state: BatchState }>("POST", `${base}/items/${item.id}/short`, { quantity: amount });
      setState(reply.state);
      report("success", `${item.sku} · ${reply.message}`, item.sku ?? "");
    } catch (error) {
      report("error", scanError(error), item.sku ?? "");
      signal("error");
    }
    focusInput();
  };

  const reset = async (item: PickItem) => {
    if (!(await confirm({ title: `Ulangi ${item.sku}?`, description: "Jumlah diambil dan kurang di baris ini dikosongkan. Kembalikan barangnya ke rak dulu bila sudah terambil.", confirmLabel: "Ulangi" }))) return;
    try {
      const reply = await request<{ message: string; state: BatchState }>("POST", `${base}/items/${item.id}/reset`, {});
      setState(reply.state);
      report("success", `${item.sku} · ${reply.message}`, item.sku ?? "");
    } catch (error) {
      report("error", scanError(error), item.sku ?? "");
    }
    focusInput();
  };

  const finishPicking = async () => {
    const left = progress.quantity - doneUnits;
    if (
      left > 0 &&
      !(await confirm({
        title: "Selesai ambil sekarang?",
        description: `${formatNumber(left)} unit belum diambil dan akan dicatat kurang. Pesanan yang kekurangan barang tidak lengkap tersortir dan dikemas biasa lewat QC Kemas.`,
        confirmLabel: "Selesai ambil",
      }))
    )
      return;
    finish.mutate({ method: "POST", path: `${base}/finish` });
  };

  return (
    <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_22rem]">
      <div className="space-y-4">
        <section className="rounded-xl border border-line bg-white p-4" aria-label="Kemajuan ambil">
          <div className="mb-2 flex items-baseline justify-between gap-2 text-sm">
            <span className="text-stone-600">
              <span className="font-semibold text-ink tabular">{formatNumber(progress.picked)}</span> / {formatNumber(progress.quantity)} unit diambil
              {progress.short ? <span className="text-red-600"> · kurang {formatNumber(progress.short)}</span> : null}
            </span>
            <span className="text-xs text-stone-400 tabular">
              {progress.lines_done}/{progress.lines} baris
            </span>
          </div>
          <ProgressBar value={percent(doneUnits, progress.quantity)} done={allDone} label="Kemajuan ambil" />
        </section>

        {allDone ? (
          <section className="rounded-xl border border-emerald-200 bg-emerald-50 p-5 text-center">
            <Icons.circleCheck className="mx-auto size-8 text-emerald-600" aria-hidden="true" />
            <p className="mt-2 text-base font-semibold text-emerald-900">Semua barang sudah diambil</p>
            <p className="mt-1 text-sm text-emerald-800">Bawa troli ke meja sortir, lalu bagi barangnya ke slot per pesanan.</p>
            <Button asChild variant="primary" className="mt-4">
              <Link href={`/pick-batches/detail/sort?id=${batch.id}`}>
                <Icons.layers /> Mulai sortir
              </Link>
            </Button>
          </section>
        ) : next ? (
          <NextCard item={next} here={location} requireLocation={state.settings.require_location_scan} onShort={() => short(next, next.remaining + next.short_quantity)} onSkip={() => setSkipped((ids) => [...ids.filter((id) => id !== next.id), next.id])} canSkip={open.length > 1} />
        ) : null}

        {!allDone ? (
          <section className="rounded-xl border border-line bg-white p-4">
            <ScanInput
              ref={input}
              value={code}
              onChange={setCode}
              onSubmit={() => scan(code)}
              busy={busy}
              label="Scan lokasi atau barang"
              placeholder={state.settings.require_location_scan && !location ? "Scan label lokasi rak dulu…" : "Scan lokasi rak atau barcode/SKU barang…"}
              buttonLabel="Scan"
              before={
                <CameraScanner
                  onCode={(scanned) => scan(scanned)}
                  onClose={focusInput}
                  title="Scan lokasi atau barang"
                  hint={next ? `Berikutnya: ${next.location_code ?? "tanpa lokasi"} · ${next.sku} ×${next.remaining}` : undefined}
                  feedback={feedback}
                />
              }
            />
            {state.settings.allow_quantity ? (
              <label className="mt-3 flex items-center gap-2 text-sm text-stone-600">
                Jumlah sekali scan
                <input
                  type="number"
                  inputMode="numeric"
                  min={1}
                  value={quantity}
                  onChange={(e) => setQuantity(e.target.value)}
                  className="h-9 w-20 rounded-md border border-line px-2 text-sm tabular"
                  aria-label="Jumlah sekali scan"
                />
              </label>
            ) : null}
            {location ? (
              <p className="mt-3 flex items-center gap-2 text-xs text-stone-500">
                <Icons.mapPin className="size-3.5" aria-hidden="true" /> Sedang di rak <span className="font-mono font-semibold text-ink">{location.code}</span>
                <button type="button" className="text-stone-400 underline" onClick={() => setLocation(null)}>
                  lepas
                </button>
              </p>
            ) : null}
            <ScanFeedback feedback={feedback} />
          </section>
        ) : null}

        <PickList items={state.items} activeId={next?.id ?? null} onShort={short} onReset={reset} editable={batch.status === "picking"} />
      </div>

      <aside className="space-y-4">
        <ScanHistory entries={history} />
        {batch.status === "picking" ? (
          <Can ability="pick-batches.pick">
            <Button variant="secondary" className="w-full" onClick={finishPicking} loading={finish.isPending}>
              <Icons.check /> Selesai ambil
            </Button>
          </Can>
        ) : null}
        <p className="px-1 text-xs leading-5 text-stone-500">
          Stok belum berkurang di tahap ini. Stok gudang dan rak dipotong saat paket diserahkan ke kurir (Serah Terima), dari rak yang sama dengan daftar ini.
        </p>
      </aside>
    </div>
  );
}

function NextCard({
  item,
  here,
  requireLocation,
  onShort,
  onSkip,
  canSkip,
}: {
  item: PickItem;
  here: { id: number; code: string } | null;
  requireLocation: boolean;
  onShort: () => void;
  onSkip: () => void;
  canSkip: boolean;
}) {
  const atRack = here && item.location_id === here.id;
  return (
    <section className="overflow-hidden rounded-xl border-2 border-ink bg-white" aria-label="Ambil berikutnya">
      <div className="flex items-center justify-between gap-3 bg-ink px-4 py-3 text-white">
        <div>
          <p className="text-[11px] uppercase tracking-wide text-white/60">Ambil di</p>
          <p className="font-mono text-2xl font-bold">{item.location_code ?? "Belum di rak"}</p>
        </div>
        {item.location_id && requireLocation ? (
          <Badge tone={atRack ? "success" : "warning"}>{atRack ? "Rak cocok" : "Scan rak dulu"}</Badge>
        ) : null}
      </div>
      <div className="flex items-center gap-3 p-4">
        <ProductThumb url={item.image_url} name={item.name ?? item.sku ?? ""} size="lg" />
        <div className="min-w-0 flex-1">
          <p className="font-mono text-base font-semibold text-ink">{item.sku}</p>
          <p className="truncate text-sm text-stone-600">{item.name}</p>
          {item.barcode ? <p className="font-mono text-[11px] text-stone-400">{item.barcode}</p> : null}
          {item.lot_label ? <p className="mt-1 text-xs font-medium text-amber-800">Batch: {item.lot_label}</p> : null}
        </div>
        <div className="text-right">
          <p className="text-[11px] uppercase text-stone-400">Ambil</p>
          <p className="text-3xl font-bold tabular text-ink">{formatNumber(item.remaining)}</p>
          <p className="text-[11px] text-stone-400">{item.unit}</p>
        </div>
      </div>
      <div className="flex gap-2 border-t border-line px-4 py-2.5">
        <Can ability="pick-batches.pick">
          <Button variant="ghost" size="sm" onClick={onShort}>
            <Icons.packageX /> Tidak ada / kurang
          </Button>
        </Can>
        {canSkip ? (
          <Button variant="ghost" size="sm" onClick={onSkip}>
            <Icons.chevronRight /> Lewati dulu
          </Button>
        ) : null}
      </div>
    </section>
  );
}

function PickList({
  items,
  activeId,
  onShort,
  onReset,
  editable,
}: {
  items: PickItem[];
  activeId: number | null;
  onShort: (item: PickItem, amount: number) => void;
  onReset: (item: PickItem) => void;
  editable: boolean;
}) {
  const [showDone, setShowDone] = useState(false);
  const open = items.filter((item) => item.remaining > 0);
  const done = items.filter((item) => item.remaining === 0);
  const rows = showDone ? [...open, ...done] : open;

  return (
    <section className="overflow-hidden rounded-xl border border-line bg-white" aria-label="Daftar ambil">
      <div className="flex items-center justify-between border-b border-line px-4 py-2.5">
        <h2 className="text-sm font-semibold text-ink">Daftar ambil · urut jalur</h2>
        {done.length ? (
          <button type="button" className="text-xs text-stone-500 underline" onClick={() => setShowDone((v) => !v)}>
            {showDone ? "Sembunyikan yang selesai" : `Tampilkan ${done.length} yang selesai`}
          </button>
        ) : null}
      </div>
      {rows.length ? (
        <ul className="divide-y divide-line">
          {rows.map((item) => (
            <li key={item.id} className={cn("flex items-center gap-3 px-4 py-2.5", item.id === activeId && "bg-amber-50", item.remaining === 0 && "opacity-60")}>
              <span className="w-20 shrink-0 font-mono text-xs font-semibold text-ink">{item.location_code ?? "—"}</span>
              <div className="min-w-0 flex-1">
                <p className="truncate font-mono text-xs text-ink">{item.sku}</p>
                <p className="truncate text-[11px] text-stone-500">{item.name}</p>
              </div>
              <span className="shrink-0 text-right text-xs tabular">
                <span className="font-semibold text-ink">{item.picked_quantity}</span>/{item.quantity}
                {item.short_quantity ? <span className="block text-[11px] text-red-600">kurang {item.short_quantity}</span> : null}
              </span>
              {editable ? (
                <Can ability="pick-batches.pick">
                  <span className="flex shrink-0 gap-1">
                    {item.short_quantity ? (
                      <Button variant="ghost" size="icon-sm" aria-label={`Hapus catatan kurang ${item.sku}`} title="Hapus catatan kurang" onClick={() => onShort(item, 0)}>
                        <Icons.undo />
                      </Button>
                    ) : null}
                    {item.picked_quantity || item.short_quantity ? (
                      <Button variant="ghost" size="icon-sm" aria-label={`Ulangi ${item.sku}`} title="Ulangi baris ini" onClick={() => onReset(item)}>
                        <Icons.refresh />
                      </Button>
                    ) : null}
                  </span>
                </Can>
              ) : null}
            </li>
          ))}
        </ul>
      ) : (
        <p className="px-4 py-6 text-center text-sm text-stone-500">Semua baris sudah selesai.</p>
      )}
    </section>
  );
}
