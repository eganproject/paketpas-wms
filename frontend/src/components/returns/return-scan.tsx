"use client";

/**
 * Panel verifikasi resi retur (admin/returns/scan + resources/js/scanner.js).
 * Kolom kode selalu difokuskan ulang supaya scanner genggam (yang mengetik
 * lalu menekan Enter) bisa dipakai beruntun. Scan yang masuk saat server
 * belum menjawab diantrekan, bukan dibuang.
 */

import { useEffect, useRef, useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { CameraScanButton, announce, cameraState, timestamp, unlockAudio, type FeedbackKind } from "@/components/adjustments/scan-tools";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { useAdminAction } from "@/hooks/use-admin-action";
import { ApiError, send } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { ReturnReceipt } from "./types";

export interface ReturnScanProgress {
  resi_verified: boolean;
  total: number;
  scanned: number;
  percentage: number;
  ready: boolean;
}

interface HistoryEntry {
  id: number;
  type: "success" | "error";
  message: string;
  code: string;
  at: string;
}

let entrySequence = 0;

export function ReturnScan({ doc, progress: initial, onVerified }: { doc: ReturnReceipt; progress: ReturnScanProgress; onVerified: () => void }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const input = useRef<HTMLInputElement>(null);
  const queue = useRef<string[]>([]);
  const busyRef = useRef(false);
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [override, setOverride] = useState<ReturnScanProgress | null>(null);
  const [feedback, setFeedback] = useState<{ type: "success" | "error"; message: string } | null>(null);
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const submitAction = useAdminAction({ followRedirect: false });
  const resetAction = useAdminAction({
    followRedirect: false,
    onSuccess: () => {
      setOverride({ ...progress, resi_verified: false, ready: false });
      setFeedback(null);
      focusInput();
    },
  });

  const progress = override ?? initial;
  const done = progress.resi_verified;
  const approver = can("returns.approve");
  const items = doc.items ?? [];

  const focusInput = () => {
    // Saat memindai lewat kamera, fokus ke kolom teks memunculkan papan ketik.
    if (cameraState.open) return;
    requestAnimationFrame(() => input.current?.focus());
  };

  useEffect(() => {
    focusInput();
  }, []);

  const report = (type: "success" | "error", message: string, scanned: string, sound: FeedbackKind) => {
    setFeedback({ type, message });
    entrySequence += 1;
    const entry = { id: entrySequence, type, message, code: scanned, at: timestamp() };
    setHistory((list) => [entry, ...list].slice(0, 8));
    announce(sound);
  };

  const process = async (scanned: string) => {
    busyRef.current = true;
    setBusy(true);
    setFeedback(null);
    let verified = false;
    try {
      const result = (await send("POST", `/admin/returns/${doc.id}/scan/resi`, { code: scanned })) as unknown as { message?: string; progress: ReturnScanProgress };
      setOverride(result.progress);
      verified = result.progress?.resi_verified ?? true;
      report("success", result.message ?? "Resi terverifikasi.", scanned, "resi");
      // Isi paket bisa berubah bila barangnya ditarik dari pesanan toko.
      onVerified();
    } catch (error) {
      const message = error instanceof ApiError ? (error.errors?.code?.[0] ?? error.message ?? "Scan gagal diproses.") : "Scan gagal diproses.";
      report("error", message, scanned, "rejected");
    } finally {
      busyRef.current = false;
      setBusy(false);
      focusInput();
    }
    // Resi sudah terverifikasi: sisa antrean pasti ditolak, jadi dibuang.
    if (verified) {
      queue.current = [];
    } else if (queue.current.length) {
      await process(queue.current.shift() as string);
    }
  };

  const submit = (raw = code) => {
    unlockAudio();
    const value = raw.trim();
    if (!value || done) return;
    setCode("");
    if (busyRef.current) {
      queue.current.push(value);
      return;
    }
    void process(value);
  };

  const onSubmitDocument = () => submitAction.mutate({ method: "POST", path: `/admin/returns/${doc.id}/submit` });

  const onReset = async () => {
    const ok = await confirm({ title: "Batalkan verifikasi resi retur?", description: "Hasil scan retur ini dihapus dan resi harus discan ulang.", confirmLabel: "Ya, batalkan", danger: true });
    if (ok) resetAction.mutate({ method: "POST", path: `/admin/returns/${doc.id}/scan/reset` });
  };

  return (
    <div className="grid grid-cols-1 gap-4 lg:grid-cols-5">
      <div className="min-w-0 space-y-4 lg:col-span-3">
        <div className={cn("rounded-2xl border p-4", done ? "border-emerald-200 bg-emerald-50" : "border-orange-200 bg-orange-50")} role="status" aria-live="polite">
          <div className="flex items-center gap-3">
            <span className={cn("inline-flex size-9 shrink-0 items-center justify-center rounded-lg", done ? "bg-emerald-600 text-white" : "bg-orange-100 text-orange-700")}>
              {done ? <Icons.check className="size-5" aria-hidden="true" /> : <Icons.key className="size-5" aria-hidden="true" />}
            </span>
            <div>
              <p className={cn("text-sm font-semibold", done ? "text-emerald-800" : "text-orange-800")}>{done ? "Resi terverifikasi" : "Menunggu scan resi retur"}</p>
              <p className={cn("mt-0.5 text-xs", done ? "text-emerald-700" : "text-orange-700")}>
                {done ? "Paket sudah dipastikan milik dokumen ini. Barang siap diterima ke stok." : "Paket retur harus dicocokkan dengan dokumen sebelum barang diterima."}
              </p>
            </div>
          </div>
        </div>

        <Card className="overflow-hidden">
          <CardHeader title="Scan nomor resi retur" description="Arahkan scanner ke label pada paket retur, atau ketik nomornya lalu tekan Enter." />
          <div className="p-4 sm:p-5">
            <div className="flex items-stretch gap-2">
              {!done ? <CameraScanButton title="Scan resi retur" hint="Arahkan ke label pada paket retur." onDetected={(detected) => submit(detected)} className="h-12" /> : null}
              <form
                className="min-w-0 flex-1"
                onSubmit={(e) => {
                  e.preventDefault();
                  submit();
                }}
              >
                <div className="relative">
                  <Icons.search className="pointer-events-none absolute left-3.5 top-1/2 size-5 -translate-y-1/2 text-stone-500" aria-hidden="true" />
                  <input
                    ref={input}
                    value={code}
                    onChange={(e) => setCode(e.target.value)}
                    type="text"
                    autoComplete="off"
                    autoCapitalize="off"
                    spellCheck={false}
                    disabled={done}
                    aria-label="Nomor resi retur"
                    placeholder="Scan atau ketik nomor resi retur…"
                    className="block h-12 w-full rounded-lg border border-line bg-white pl-11 pr-24 font-mono text-base text-ink outline-none placeholder:font-sans placeholder:text-sm focus:border-ink focus:ring-2 focus:ring-ink/10 disabled:opacity-60"
                  />
                  <div className="absolute inset-y-0 right-0 flex items-center pr-1.5">
                    <Button type="submit" className="h-9" disabled={busy || done || !code.trim()}>
                      {busy ? "…" : "Proses"}
                    </Button>
                  </div>
                </div>
              </form>
            </div>

            {feedback ? (
              <div className={cn("mt-4 flex items-start gap-3 rounded-lg p-3.5", feedback.type === "success" ? "bg-emerald-100" : "bg-red-100")} role={feedback.type === "error" ? "alert" : "status"}>
                {feedback.type === "success" ? (
                  <Icons.circleCheck className="mt-0.5 size-4 shrink-0 text-emerald-700" aria-hidden="true" />
                ) : (
                  <Icons.circleX className="mt-0.5 size-4 shrink-0 text-red-600" aria-hidden="true" />
                )}
                <p className={cn("text-sm", feedback.type === "success" ? "text-emerald-800" : "text-red-700")}>{feedback.message}</p>
              </div>
            ) : null}
          </div>
        </Card>

        {history.length ? (
          <Card className="overflow-hidden">
            <CardHeader title="Riwayat Scan" />
            <ul className="divide-y divide-stone-100">
              {history.map((entry) => (
                <li key={entry.id} className="flex items-center gap-3 px-4 py-2.5 sm:px-5">
                  <span className={cn("inline-flex size-6 shrink-0 items-center justify-center rounded-full", entry.type === "success" ? "bg-emerald-100 text-emerald-700" : "bg-red-100 text-red-700")}>
                    {entry.type === "success" ? <Icons.check className="size-3" aria-label="Berhasil" /> : <Icons.close className="size-3" aria-label="Gagal" />}
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-xs text-stone-700">{entry.message}</p>
                    <p className="truncate font-mono text-[11px] text-stone-400">{entry.code}</p>
                  </div>
                  <span className="shrink-0 font-mono text-[11px] text-stone-400">{entry.at}</span>
                </li>
              ))}
            </ul>
          </Card>
        ) : null}
      </div>

      <div className="min-w-0 space-y-4 lg:col-span-2">
        <Card className="overflow-hidden">
          <CardHeader
            title="Isi Paket Retur"
            description={`${formatNumber(doc.good_quantity)} layak jual · ${formatNumber(doc.damaged_quantity)} rusak · ${formatNumber(doc.missing_quantity)} hilang`}
          />
          {items.length ? (
            <ul className="divide-y divide-stone-100">
              {items.map((item) => {
                const flagged = item.missing_quantity > 0 || item.damaged_quantity > 0;
                return (
                  <li key={item.id} className="flex items-start gap-3 px-4 py-3">
                    <span className={cn("mt-0.5 inline-flex size-6 shrink-0 items-center justify-center rounded-full", flagged ? "bg-amber-100 text-amber-700" : "bg-emerald-100 text-emerald-700")}>
                      {flagged ? <Icons.warning className="size-3" aria-hidden="true" /> : <Icons.check className="size-3" aria-hidden="true" />}
                    </span>
                    <div className="min-w-0 flex-1">
                      {item.product ? <Sku value={item.product.sku} /> : null}
                      <p className="mt-1 text-sm font-medium text-ink">{item.product?.name ?? "Barang dihapus"}</p>
                    </div>
                    <div className="shrink-0 text-right">
                      <p className="text-sm font-semibold text-ink tabular">{formatNumber(item.quantity)}</p>
                      <p className={cn("text-[11px]", flagged ? "text-orange-600" : "text-emerald-700")}>{item.condition_summary}</p>
                    </div>
                  </li>
                );
              })}
            </ul>
          ) : (
            <p className="px-4 py-6 text-center text-sm text-stone-500">Belum ada baris barang.</p>
          )}
        </Card>

        <Card className="p-4">
          {progress.ready ? (
            <div>
              <div className="flex items-start gap-3 rounded-lg bg-emerald-100 p-3.5">
                <Icons.circleCheck className="mt-0.5 size-4 shrink-0 text-emerald-700" aria-hidden="true" />
                <div>
                  <p className="text-sm font-semibold text-emerald-800">Siap diterima</p>
                  <p className="mt-0.5 text-xs text-emerald-700">{formatNumber(doc.good_quantity)} unit layak jual akan kembali ke stok.</p>
                </div>
              </div>
              <Can ability="returns.post">
                <Button size="lg" className="mt-4 w-full" onClick={onSubmitDocument} loading={submitAction.isPending}>
                  {approver ? <Icons.check /> : <Icons.clock />}
                  {approver ? "Terima Retur" : "Ajukan Persetujuan"}
                </Button>
              </Can>
            </div>
          ) : (
            <div className="flex items-start gap-3 rounded-lg bg-stone-50 p-3.5">
              <Icons.lock className="mt-0.5 size-5 shrink-0 text-stone-400" aria-hidden="true" />
              <div>
                <p className="text-sm font-semibold text-ink">Belum bisa diterima</p>
                <p className="mt-0.5 text-xs text-stone-500">Scan resi retur terlebih dahulu untuk memastikan paket sesuai dokumen.</p>
              </div>
            </div>
          )}
          {doc.is_editable && done ? (
            <Button variant="ghost" className="mt-3 w-full" onClick={onReset} loading={resetAction.isPending}>
              <Icons.refresh /> Batalkan Verifikasi
            </Button>
          ) : null}
        </Card>

        <Card className="p-4">
          <p className="text-sm font-semibold text-ink">Nomor resi retur</p>
          <p className="mt-1 break-all font-mono text-sm font-semibold text-ink">{doc.tracking_number}</p>
          <p className="mt-2 flex items-start gap-1.5 text-[11px] leading-relaxed text-stone-500">
            <Icons.info className="mt-px size-3.5 shrink-0 text-stone-300" aria-hidden="true" />
            Scan harus cocok persis dengan nomor ini. Huruf besar/kecil dan spasi diabaikan.
          </p>
        </Card>
      </div>
    </div>
  );
}
