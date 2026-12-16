"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { Icons } from "@/components/icons";
import { cn } from "@/lib/utils";
import { cameraState, unlockAudio } from "./scan-feedback";

/**
 * Tombol kamera dan layar pemindaiannya (admin/partials/camera-scan.blade.php).
 *
 * Memakai BarcodeDetector bawaan peramban. Di peramban tanpa fitur itu
 * (misalnya Safari di iPhone) layar menjelaskan bahwa kamera tidak bisa
 * dipakai, dan operator memakai scanner atau mengetik kodenya.
 */
const FORMATS = ["qr_code", "code_128", "code_39", "ean_13", "ean_8", "itf", "codabar", "upc_a", "upc_e"];

interface Detector {
  detect(source: HTMLVideoElement): Promise<Array<{ rawValue?: string }>>;
}

export interface CameraLine {
  id: number | string;
  sku: string;
  scanned: number;
  quantity: number;
  completed: boolean;
}

export interface CameraFeedback {
  type: "success" | "error";
  message: string;
}

function explain(error: unknown): string {
  const name = (error as { name?: string } | null)?.name ?? "";
  return (
    {
      NotAllowedError: "Izin kamera ditolak. Aktifkan lewat pengaturan situs di peramban.",
      NotFoundError: "Tidak ada kamera yang bisa dipakai pada perangkat ini.",
      NotReadableError: "Kamera sedang dipakai aplikasi lain.",
    }[name] ?? "Kamera gagal dibuka. Coba lagi, atau gunakan scanner."
  );
}

export function CameraScanner({
  onCode,
  onClose,
  step,
  title,
  hint,
  lines,
  feedback,
  buttonClassName,
}: {
  onCode: (code: string) => void;
  onClose?: () => void;
  step?: 1 | 2;
  title?: string;
  hint?: string;
  lines?: CameraLine[];
  feedback?: CameraFeedback | null;
  buttonClassName?: string;
}) {
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [torchOn, setTorchOn] = useState(false);
  const [streaming, setStreaming] = useState(false);
  const video = useRef<HTMLVideoElement>(null);
  const stream = useRef<MediaStream | null>(null);
  const loop = useRef<number | null>(null);
  const last = useRef({ code: "", at: 0 });
  const onCodeRef = useRef(onCode);
  useEffect(() => {
    onCodeRef.current = onCode;
  }, [onCode]);

  const stop = useCallback(
    ({ keepOpen = false } = {}) => {
      if (loop.current !== null) cancelAnimationFrame(loop.current);
      loop.current = null;
      stream.current?.getTracks().forEach((track) => track.stop());
      stream.current = null;
      setStreaming(false);
      setTorchOn(false);
      if (!keepOpen) {
        setOpen(false);
        setError("");
        cameraState.open = false;
        onClose?.();
      }
    },
    [onClose],
  );

  useEffect(() => () => stop({ keepOpen: true }), [stop]);

  useEffect(() => {
    if (!open) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") stop();
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open, stop]);

  const start = async () => {
    setOpen(true);
    setError("");
    cameraState.open = true;
    (document.activeElement as HTMLElement | null)?.blur?.();
    unlockAudio();

    if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
      setError(window.isSecureContext ? "Peramban ini tidak mengizinkan akses kamera." : "Kamera hanya bisa dipakai lewat HTTPS. Buka aplikasi dengan alamat https://");
      return;
    }
    const Ctor = (window as unknown as { BarcodeDetector?: new (options: { formats: string[] }) => Detector }).BarcodeDetector;
    if (!Ctor) {
      setError("Peramban ini belum bisa membaca barcode dari kamera. Gunakan scanner, atau ketik kodenya.");
      return;
    }

    setBusy(true);
    try {
      const engine = new Ctor({ formats: FORMATS });
      stream.current = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: "environment" }, width: { ideal: 1280 } }, audio: false });
      setStreaming(true);
      const el = video.current;
      if (!el) return;
      el.srcObject = stream.current;
      await el.play();
      const tick = async () => {
        if (!stream.current) return;
        if (el.videoWidth) {
          try {
            const [found] = await engine.detect(el);
            if (found?.rawValue) {
              const now = Date.now();
              // Kode yang sama dalam 1,5 detik dianggap satu bacaan.
              if (!(found.rawValue === last.current.code && now - last.current.at < 1500)) {
                last.current = { code: found.rawValue, at: now };
                navigator.vibrate?.(25);
                onCodeRef.current(found.rawValue);
              }
            }
          } catch {
            // Bingkai gagal dibaca: coba bingkai berikutnya.
          }
        }
        loop.current = requestAnimationFrame(tick);
      };
      loop.current = requestAnimationFrame(tick);
    } catch (e) {
      setError(explain(e));
      stop({ keepOpen: true });
    } finally {
      setBusy(false);
    }
  };

  const toggleTorch = async () => {
    const track = stream.current?.getVideoTracks?.()[0];
    const capabilities = track?.getCapabilities?.() as { torch?: boolean } | undefined;
    if (!track || !capabilities?.torch) {
      setError("Lampu tidak tersedia pada kamera ini.");
      return;
    }
    const next = !torchOn;
    setTorchOn(next);
    try {
      await track.applyConstraints({ advanced: [{ torch: next } as MediaTrackConstraintSet] });
    } catch {
      setTorchOn(false);
    }
  };

  return (
    <>
      <button
        type="button"
        onClick={start}
        title="Pindai dengan kamera"
        className={cn(
          "inline-flex shrink-0 items-center justify-center gap-2 self-stretch rounded-lg px-3 text-sm transition-colors sm:px-3.5 lg:hidden",
          buttonClassName ?? "bg-stone-100 text-stone-700 hover:bg-stone-200",
        )}
      >
        <Icons.camera className="size-[18px] shrink-0" aria-hidden="true" />
        <span className="hidden sm:inline">Kamera</span>
        <span className="sr-only">Pindai dengan kamera</span>
      </button>
      {open && typeof document !== "undefined"
        ? createPortal(
            <div role="dialog" aria-modal="true" aria-label={title ?? "Pindai dengan kamera"} className="fixed inset-0 z-[60] flex flex-col bg-stone-950">
              <div className={cn("shrink-0 px-4 py-3 pt-[max(0.75rem,env(safe-area-inset-top))] transition-colors", step && step > 1 ? "bg-amber-500" : "bg-stone-900")}>
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0 flex-1">
                    {step ? (
                      <div className="flex items-center gap-1.5">
                        {[1, 2].map((n) => (
                          <span key={n} className={cn("h-1.5 w-8 rounded-full", step >= n ? "bg-white" : "bg-white/25")} />
                        ))}
                        <span className="ml-1 text-[11px] text-white/70">Langkah {step} dari 2</span>
                      </div>
                    ) : null}
                    <p className="mt-1.5 truncate text-lg font-semibold leading-tight text-white">{title ?? "Pindai dengan Kamera"}</p>
                  </div>
                  <button type="button" onClick={() => stop()} className="inline-flex size-10 shrink-0 items-center justify-center rounded-full bg-white/15 text-white hover:bg-white/25">
                    <Icons.close className="size-5" aria-hidden="true" />
                    <span className="sr-only">Tutup</span>
                  </button>
                </div>
              </div>

              <div className="relative min-h-0 flex-1 overflow-hidden">
                <video ref={video} playsInline muted autoPlay className="h-full w-full object-cover" />
                {!error ? (
                  <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
                    <div className="h-48 w-72 max-w-[80vw] rounded-2xl border-2 border-white/70 shadow-[0_0_0_100vmax_rgba(10,10,10,0.45)]" />
                  </div>
                ) : null}
                {busy ? (
                  <div className="absolute inset-0 flex items-center justify-center">
                    <Icons.spinner className="size-8 animate-spin text-white" aria-label="Membuka kamera" />
                  </div>
                ) : null}
                {error ? (
                  <div className="absolute inset-0 flex items-center justify-center px-8">
                    <div role="alert" className="rounded-2xl bg-white/10 p-5 text-center ring-1 ring-inset ring-white/15">
                      <Icons.circleX className="mx-auto size-8 text-red-300" aria-hidden="true" />
                      <p className="mt-3 text-sm leading-relaxed text-white">{error}</p>
                    </div>
                  </div>
                ) : null}
              </div>

              {lines && lines.length ? (
                <div className="max-h-32 shrink-0 overflow-y-auto border-t border-white/10 bg-stone-900/80">
                  {lines.map((line) => (
                    <div key={line.id} className="flex items-center gap-2.5 border-b border-white/5 px-4 py-2">
                      <span className={cn("inline-flex size-5 shrink-0 items-center justify-center rounded-full text-[10px]", line.completed ? "bg-emerald-500 text-white" : "bg-white/15 text-white/60")}>
                        {line.completed ? <Icons.check className="size-3" aria-hidden="true" /> : null}
                      </span>
                      <p className={cn("min-w-0 flex-1 truncate font-mono text-xs", line.completed ? "text-white/40 line-through" : "text-white")}>{line.sku}</p>
                      <p className={cn("shrink-0 text-xs font-semibold tabular-nums", line.completed ? "text-emerald-300" : "text-white")}>
                        {line.scanned}/{line.quantity}
                      </p>
                    </div>
                  ))}
                </div>
              ) : null}

              <div className="shrink-0 space-y-3 px-4 py-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
                <div
                  aria-live="assertive"
                  className={cn(
                    "flex min-h-[4.5rem] items-start gap-3 rounded-2xl px-4 py-3 transition-colors",
                    feedback ? (feedback.type === "success" ? "bg-emerald-500 ring-1 ring-inset ring-emerald-300/40" : "bg-red-600 ring-1 ring-inset ring-red-300/40") : "bg-white/[0.06]",
                  )}
                >
                  {feedback?.type === "success" ? (
                    <Icons.circleCheck className="mt-0.5 size-6 shrink-0 text-white" aria-hidden="true" />
                  ) : feedback ? (
                    <Icons.circleX className="mt-0.5 size-6 shrink-0 text-white" aria-hidden="true" />
                  ) : (
                    <Icons.camera className="mt-0.5 size-6 shrink-0 text-white/30" aria-hidden="true" />
                  )}
                  <div className="min-w-0 flex-1 self-center">
                    <p className={cn("text-base font-semibold leading-snug", feedback ? "text-white" : "text-white/40")}>{feedback ? feedback.message : "Arahkan kamera ke kode"}</p>
                    {hint && !feedback ? <p className="mt-1 text-xs text-white/70">{hint}</p> : null}
                  </div>
                </div>
                <div className="flex items-center gap-2">
                  {streaming ? (
                    <button
                      type="button"
                      onClick={toggleTorch}
                      aria-pressed={torchOn}
                      className={cn("inline-flex h-12 flex-1 items-center justify-center gap-2 rounded-2xl text-sm font-semibold", torchOn ? "bg-white text-stone-950" : "bg-white/10 text-white ring-1 ring-inset ring-white/15")}
                    >
                      {torchOn ? "Lampu Menyala" : "Nyalakan Lampu"}
                    </button>
                  ) : null}
                  <button type="button" onClick={() => stop()} className="inline-flex h-12 flex-1 items-center justify-center rounded-2xl bg-white text-sm font-semibold text-stone-950 hover:bg-white/90">
                    Selesai
                  </button>
                </div>
              </div>
            </div>,
            document.body,
          )
        : null}
    </>
  );
}
