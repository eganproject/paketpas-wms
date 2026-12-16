"use client";

import Link from "next/link";
import { useCallback, useEffect, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { ProductThumb, Sku } from "@/components/domain/product";
import { useRedirectingPage } from "@/components/inbounds/use-redirecting-page";
import { CameraScanner } from "@/components/outbounds/camera-scanner";
import { cameraState, scanError, signal, timestamp, type ScanSound } from "@/components/outbounds/scan-feedback";
import { ProgressBar, ScanFeedback, ScanHistory, ScanInput, type HistoryEntry } from "@/components/outbounds/scan-input";
import type { ScanPageData, ScanProgress, ScanResult } from "@/components/outbounds/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useQueryState } from "@/hooks/use-query-state";
import { request } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

/** Panel verifikasi scan dokumen marketplace (admin/outbounds/scan.blade.php). */
export default function OutboundScanPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useRedirectingPage<ScanPageData>(id ? `/admin/outbounds/${id}/scan` : null);

  if (!id) {
    return <EmptyState title="Dokumen tidak dipilih" description="Buka panel scan dari detail dokumen pengiriman." />;
  }
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;

  return <Scanner key={data.outbound.id} data={data} onReload={() => refetch()} />;
}

function Scanner({ data, onReload }: { data: ScanPageData; onReload: () => void }) {
  const { outbound } = data;
  const { can } = useSession();
  const confirm = useConfirm();
  const queryClient = useQueryClient();
  const [progress, setProgress] = useState<ScanProgress>(data.progress);
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState<{ type: "success" | "error"; message: string } | null>(null);
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const input = useRef<HTMLInputElement>(null);
  const queue = useRef<string[]>([]);
  const busyRef = useRef(false);
  const progressRef = useRef(progress);
  const action = useAdminAction({ followRedirect: false, onSuccess: () => onReload() });

  // Data baru dari server (setelah reset atau sinkron barang) menggantikan progres lokal.
  useEffect(() => {
    setProgress(data.progress);
    progressRef.current = data.progress;
  }, [data.progress]);

  const isResiStage = !progress.resi_verified;
  const canApprove = can("outbounds.approve");
  const total = outbound.total_quantity ?? progress.total;

  const focusInput = useCallback(() => {
    // Saat kamera terbuka, fokus ke kolom teks memunculkan papan ketik.
    if (cameraState.open) return;
    requestAnimationFrame(() => input.current?.focus());
  }, []);

  useEffect(() => {
    focusInput();
  }, [focusInput]);

  const announce = useCallback((type: "success" | "error", message: string, scanned: string, sound: ScanSound) => {
    setFeedback({ type, message });
    setHistory((entries) => [{ id: Date.now() + Math.random(), type, message, code: scanned, at: timestamp() }, ...entries].slice(0, 8));
    signal(sound);
  }, []);

  const runOne = useCallback(
    async (scanned: string) => {
      const wasResi = !progressRef.current.resi_verified;
      try {
        const result = await request<ScanResult>("POST", `/admin/outbounds/${outbound.id}/scan/${wasResi ? "resi" : "item"}`, { code: scanned });
        progressRef.current = result.progress;
        setProgress(result.progress);
        announce("success", result.message, scanned, wasResi ? "resi" : "item");
        // Detail dokumen di tempat lain ikut segar (jumlah discan, tahap).
        void queryClient.invalidateQueries({ queryKey: ["admin", `/admin/outbounds/${outbound.id}`] });
      } catch (err) {
        announce("error", scanError(err), scanned, wasResi ? "rejected" : "error");
      }
    },
    [announce, outbound.id, queryClient],
  );

  /** Kirim scan lalu sisa antreannya satu per satu. */
  const process = useCallback(
    async (first: string) => {
      busyRef.current = true;
      setBusy(true);
      setFeedback(null);
      try {
        let next: string | undefined = first;
        while (next) {
          await runOne(next);
          // Dokumen sudah lengkap: sisa antrean pasti ditolak, jadi dibuang.
          if (progressRef.current.ready) queue.current = [];
          next = queue.current.shift();
        }
      } finally {
        busyRef.current = false;
        setBusy(false);
        focusInput();
      }
    },
    [focusInput, runOne],
  );

  const submit = useCallback(
    (value?: string) => {
      const scanned = (value ?? code).trim();
      if (!scanned) return;
      setCode("");
      // Scanner genggam tidak menunggu jawaban server: scan berikutnya diantrekan.
      if (busyRef.current) {
        queue.current.push(scanned);
        return;
      }
      void process(scanned);
    },
    [code, process],
  );

  const reset = async () => {
    const ok = await confirm({
      title: "Ulangi scan dari awal?",
      description: "Semua hasil scan dokumen ini dihapus dan harus discan ulang.",
      confirmLabel: "Ya, ulangi",
      danger: true,
    });
    if (!ok) return;
    setFeedback(null);
    setHistory([]);
    action.mutate({ path: `/admin/outbounds/${outbound.id}/scan/reset` });
  };

  const submitDocument = () => {
    action.mutate({ path: `/admin/outbounds/${outbound.id}/submit` });
  };

  const itemProgress = (itemId: number) => progress.items.find((item) => item.id === itemId) ?? { scanned: 0, quantity: 0, completed: false };
  const cameraLines = outbound.items.map((item) => {
    const p = itemProgress(item.id);
    return { id: item.id, sku: item.product?.sku ?? "", scanned: p.scanned, quantity: item.quantity, completed: p.completed };
  });

  const readyText = canApprove
    ? "Isi paket sudah sesuai pesanan. Tekan Proses & Kirim untuk mengurangi stok."
    : "Isi paket sudah sesuai. Ajukan persetujuan untuk diproses.";

  return (
    <div className="space-y-4">
      <PageHeader
        back={
          <Link href={`/outbounds/detail?id=${outbound.id}`} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> {outbound.code}
          </Link>
        }
        title={
          <span className="inline-flex flex-wrap items-center gap-2">
            Scan <span className="font-mono">{outbound.code}</span>
            {outbound.marketplace ? <Badge tone="info">{outbound.marketplace}</Badge> : null}
          </span>
        }
        actions={
          <div className="text-right" aria-live="polite">
            <p className="text-lg font-semibold leading-tight text-ink tabular">
              {formatNumber(progress.scanned)}
              <span className="text-stone-400">/{formatNumber(total)}</span>
            </p>
            <p className="text-[11px] text-stone-500">unit discan</p>
          </div>
        }
      />

      {!outbound.is_editable ? (
        <div className="rounded-lg border border-line bg-stone-50 px-4 py-3 text-sm text-stone-700">
          Dokumen ini berstatus <strong>{outbound.status_label}</strong>.{" "}
          <Link href={`/outbounds/detail?id=${outbound.id}`} className="font-medium text-ink underline underline-offset-4">
            Lihat detail dokumen
          </Link>
        </div>
      ) : null}

      <dl className="grid grid-cols-1 gap-x-6 gap-y-2 rounded-xl border border-line bg-white px-4 py-3 text-sm sm:grid-cols-3">
        <div className="min-w-0">
          <dt className="text-xs text-stone-500">No. Resi</dt>
          <dd className="break-all font-mono text-ink">{outbound.tracking_number ?? "-"}</dd>
        </div>
        <div className="min-w-0">
          <dt className="text-xs text-stone-500">Penerima</dt>
          <dd className="truncate text-ink">{outbound.recipient ?? "-"}</dd>
        </div>
        <div className="min-w-0">
          <dt className="text-xs text-stone-500">No. Pesanan</dt>
          <dd className="truncate text-ink">{outbound.shipment_order?.order_number || "-"}</dd>
        </div>
      </dl>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-5">
        <div className="space-y-4 lg:col-span-3">
          <section
            aria-label="Panel scan"
            className={cn("overflow-hidden rounded-xl border bg-white transition", progress.ready ? "border-emerald-500 bg-emerald-50 ring-1 ring-emerald-500" : "border-line")}
          >
            <div className="px-5 pt-6 text-center sm:px-10">
              <span className={cn("inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-medium", progress.ready ? "bg-emerald-100 text-emerald-800" : "bg-stone-100 text-stone-700")}>
                <span className={cn("inline-flex size-4 items-center justify-center rounded-full text-[10px] font-bold text-white", progress.ready ? "bg-emerald-600" : "bg-stone-900")}>
                  {isResiStage ? "1" : "2"}
                </span>
                {isResiStage ? "Langkah 1 dari 2" : "Langkah 2 dari 2"}
              </span>
              <h2 className={cn("mt-3 text-xl font-semibold sm:text-2xl", progress.ready ? "text-emerald-800" : "text-ink")}>
                {progress.ready ? "Semua barang sudah discan" : isResiStage ? "Scan resi pesanan" : "Scan barcode barang"}
              </h2>
              <p className={cn("mx-auto mt-2 max-w-md text-sm leading-relaxed", progress.ready ? "text-emerald-800" : "text-stone-500")}>
                {progress.ready
                  ? readyText
                  : isResiStage
                    ? "Cocokkan label resi pada paket dengan dokumen ini."
                    : `Sisa ${formatNumber(progress.total - progress.scanned)} unit lagi. Setiap scan menambah satu unit.`}
              </p>
            </div>

            <div className="p-5 sm:p-8 sm:pt-6">
              {!progress.ready ? (
                <ScanInput
                  ref={input}
                  value={code}
                  onChange={setCode}
                  onSubmit={() => submit()}
                  busy={busy}
                  label={isResiStage ? "Nomor resi" : "Barcode atau SKU barang"}
                  placeholder={isResiStage ? "Scan atau ketik nomor resi…" : "Scan barcode atau ketik SKU barang…"}
                  before={
                    <CameraScanner
                      onCode={(scanned) => submit(scanned)}
                      onClose={focusInput}
                      step={isResiStage ? 1 : 2}
                      title={isResiStage ? "Scan label resi" : "Scan barcode barang"}
                      hint={isResiStage ? "Arahkan ke label resi pada paket." : `${progress.scanned}/${progress.total} unit terpindai.`}
                      lines={isResiStage ? undefined : cameraLines}
                      feedback={feedback}
                    />
                  }
                />
              ) : null}

              <ScanFeedback feedback={feedback} />

              {!isResiStage || progress.ready ? (
                <div className="mt-6">
                  <div className="mb-2 flex items-center justify-between text-xs">
                    <span className={progress.ready ? "text-emerald-800" : "text-stone-500"}>Progres scan barang</span>
                    <span className={cn("font-semibold", progress.ready ? "text-emerald-800" : "text-ink")}>{progress.percentage}%</span>
                  </div>
                  <ProgressBar value={progress.percentage} done={progress.ready} label="Progres scan barang" />
                </div>
              ) : null}

              {progress.ready && outbound.is_editable ? (
                <Can ability="outbounds.post">
                  <Button
                    type="button"
                    size="lg"
                    className="mt-6 w-full bg-emerald-600 text-white hover:bg-emerald-700"
                    onClick={submitDocument}
                    disabled={action.isPending}
                  >
                    {canApprove ? <Icons.check /> : <Icons.clock />}
                    {canApprove ? "Proses & Kirim" : "Ajukan Persetujuan"}
                  </Button>
                </Can>
              ) : null}
            </div>
          </section>

          <ScanHistory entries={history} />
        </div>

        <div className="lg:col-span-2">
          <section aria-label="Barang yang harus discan" className="overflow-hidden rounded-xl border border-line bg-white lg:sticky lg:top-24">
            <div className="border-b border-line px-4 py-3">
              <h2 className="text-base font-semibold text-ink">Barang yang Harus Discan</h2>
              <p className="mt-0.5 text-xs text-stone-500">
                {outbound.items.length} SKU · {formatNumber(total)} unit
                {outbound.shipment_order_id ? " · dari pesanan toko" : ""}
              </p>
              <p className="mt-1.5 flex items-start gap-1.5 text-[11px] leading-relaxed text-stone-500">
                <Icons.info className="mt-px size-3.5 shrink-0" aria-hidden="true" />
                Setiap barang bisa discan lewat barcode maupun SKU-nya.
              </p>
            </div>

            {outbound.bundles.length ? (
              <div className="border-b border-blue-200 bg-blue-50 px-4 py-3 text-blue-800">
                <p className="text-xs text-blue-700">Isi paket yang dirakit</p>
                <ul className="mt-2 space-y-1.5">
                  {outbound.bundles.map((bundle, index) => (
                    <li key={bundle.id ?? index} className="flex items-center justify-between gap-3 text-xs">
                      <span className="min-w-0 truncate">
                        <span className="font-mono text-blue-700">{bundle.bundle?.sku}</span> <span className="text-blue-400">·</span> {bundle.bundle?.name}
                      </span>
                      <span className="shrink-0 font-semibold">×{bundle.quantity}</span>
                    </li>
                  ))}
                </ul>
                <p className="mt-2 text-[11px] leading-relaxed text-blue-700">Yang discan tetap barangnya satu per satu, paketnya sendiri tidak punya barcode.</p>
              </div>
            ) : null}

            <ul className="max-h-[28rem] divide-y divide-line overflow-y-auto">
              {outbound.items.map((item) => {
                const p = itemProgress(item.id);
                const pct = Math.min(100, (p.scanned / Math.max(item.quantity, 1)) * 100);
                return (
                  <li key={item.id} className={cn("px-4 py-3 transition", p.completed && "bg-emerald-50")}>
                    <div className="flex items-start gap-3">
                      <span
                        className={cn(
                          "mt-0.5 inline-flex size-6 shrink-0 items-center justify-center rounded-full transition",
                          p.completed ? "bg-emerald-600 text-white" : "bg-stone-100 text-stone-400",
                        )}
                      >
                        {p.completed ? <Icons.check className="size-3" aria-label="Selesai" /> : null}
                      </span>
                      <ProductThumb url={item.product?.image_url} name={item.product?.name ?? ""} size="md" />
                      <div className="min-w-0 flex-1">
                        {item.product ? <Sku value={item.product.sku} /> : null}
                        <p className="mt-1 text-sm font-medium text-ink">{item.product?.name ?? "Barang dihapus"}</p>
                        {item.product?.barcode ? (
                          <p className="font-mono text-[11px] text-stone-400">Barcode {item.product.barcode}</p>
                        ) : (
                          <p className="text-[11px] text-stone-400">Tanpa barcode, scan pakai SKU</p>
                        )}
                        <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-stone-100">
                          <div className={cn("h-full rounded-full transition-all duration-300", p.completed ? "bg-emerald-500" : "bg-blue-500")} style={{ width: `${pct}%` }} />
                        </div>
                      </div>
                      <div className="shrink-0 text-right">
                        <p className="text-sm font-semibold text-ink tabular">
                          {p.scanned}
                          <span className="text-stone-300">/{item.quantity}</span>
                        </p>
                        <p className={cn("text-[11px]", p.completed ? "text-emerald-700" : "text-stone-400")}>{p.completed ? "selesai" : `sisa ${item.quantity - p.scanned}`}</p>
                      </div>
                    </div>
                  </li>
                );
              })}
            </ul>
          </section>
        </div>
      </div>

      <nav aria-label="Aksi lain" className="flex flex-wrap items-center justify-center gap-x-6 gap-y-2 pt-2 text-xs text-stone-500">
        <Link href={`/outbounds/detail?id=${outbound.id}`} className="text-stone-700 underline-offset-4 hover:underline">
          Lihat detail dokumen
        </Link>
        {outbound.is_editable ? (
          <button type="button" onClick={reset} className="text-stone-700 underline-offset-4 hover:text-ink hover:underline">
            Ulangi scan dari awal
          </button>
        ) : null}
        <Can ability="outbounds.create">
          <Link href="/outbounds/marketplace" className="text-stone-700 underline-offset-4 hover:underline">
            Scan pesanan lain
          </Link>
        </Can>
      </nav>
    </div>
  );
}
