"use client";

/**
 * Alat bersama layar scan (stasiun hitung opname, scan resi retur, stasiun
 * retur): bunyi dan getar umpan balik (resources/js/feedback.js) dan tombol
 * kamera (partials/camera-scan). Kamera memakai BarcodeDetector bawaan
 * peramban; di peramban yang tidak punya, tombolnya tidak muncul dan
 * pemindai fisik atau ketikan tetap jalan.
 */

import { useCallback, useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { Icons } from "@/components/icons";
import { cn } from "@/lib/utils";

/* ------------------------------------------------------------- bunyi -- */

export type FeedbackKind = "resi" | "item" | "complete" | "rejected" | "error";

const TONES: Record<FeedbackKind, Array<{ hz: number; ms: number }>> = {
  resi: [
    { hz: 784, ms: 90 },
    { hz: 1175, ms: 130 },
  ],
  item: [{ hz: 1568, ms: 70 }],
  complete: [
    { hz: 784, ms: 80 },
    { hz: 1175, ms: 80 },
    { hz: 1568, ms: 180 },
  ],
  rejected: [
    { hz: 587, ms: 110 },
    { hz: 0, ms: 60 },
    { hz: 587, ms: 110 },
  ],
  error: [
    { hz: 262, ms: 140 },
    { hz: 175, ms: 220 },
  ],
};

const BUZZ: Record<FeedbackKind, number[]> = {
  resi: [60],
  item: [35],
  complete: [50, 70, 50],
  rejected: [90, 70, 90],
  error: [120, 80, 120, 80, 120],
};

const VOLUME = 0.45;

let audio: AudioContext | null = null;

/** Siapkan audio saat ada sentuhan; ponsel menolak bunyi sebelum itu. */
export function unlockAudio() {
  try {
    const w = window as unknown as { AudioContext?: typeof AudioContext; webkitAudioContext?: typeof AudioContext };
    const Ctor = w.AudioContext ?? w.webkitAudioContext;
    if (!Ctor) return;
    audio ??= new Ctor();
    if (audio.state === "suspended") void audio.resume();
  } catch {
    /* audio diblokir; umpan balik visual tetap ada */
  }
}

/** Bunyi dan getar untuk satu kejadian scan. */
export function announce(kind: FeedbackKind) {
  try {
    unlockAudio();
    if (audio) {
      let at = audio.currentTime;
      for (const { hz, ms } of TONES[kind]) {
        const seconds = ms / 1000;
        if (hz > 0) {
          const osc = audio.createOscillator();
          const gain = audio.createGain();
          osc.type = "square";
          osc.frequency.value = hz;
          gain.gain.setValueAtTime(VOLUME, at);
          gain.gain.exponentialRampToValueAtTime(0.001, at + seconds);
          osc.connect(gain).connect(audio.destination);
          osc.start(at);
          osc.stop(at + seconds);
        }
        at += seconds;
      }
    }
  } catch {
    /* abaikan */
  }
  try {
    navigator.vibrate?.(BUZZ[kind]);
  } catch {
    /* abaikan */
  }
}

/** Jam saat ini, HH.MM.SS. */
export function timestamp(): string {
  return new Date().toLocaleTimeString("id-ID", { hour: "2-digit", minute: "2-digit", second: "2-digit", timeZone: "Asia/Jakarta" });
}

/* ------------------------------------------------------------ kamera -- */

interface DetectedBarcode {
  rawValue: string;
}
interface BarcodeDetectorLike {
  detect(source: CanvasImageSource): Promise<DetectedBarcode[]>;
}
type BarcodeDetectorCtor = new (options?: { formats?: string[] }) => BarcodeDetectorLike;

function detectorCtor(): BarcodeDetectorCtor | null {
  if (typeof window === "undefined") return null;
  const ctor = (window as unknown as { BarcodeDetector?: BarcodeDetectorCtor }).BarcodeDetector;
  return ctor && typeof navigator.mediaDevices?.getUserMedia === "function" ? ctor : null;
}

/** Status kamera bersama: saat terbuka, kolom teks tidak direbut fokusnya (papan ketik menutupi kamera). */
export const cameraState = { open: false };

/**
 * Tombol kamera dan layar pemindaiannya. Kamera tetap menyala setelah satu
 * kode terbaca supaya beberapa barang bisa dipindai berturut-turut.
 */
export function CameraScanButton({
  onDetected,
  title,
  hint,
  className,
  disabled,
}: {
  onDetected: (code: string) => void;
  title: string;
  hint?: string;
  className?: string;
  disabled?: boolean;
}) {
  const [supported, setSupported] = useState(false);
  const [open, setOpen] = useState(false);
  const [last, setLast] = useState<string | null>(null);
  const [failure, setFailure] = useState<string | null>(null);
  const video = useRef<HTMLVideoElement>(null);
  const stream = useRef<MediaStream | null>(null);
  const timer = useRef<number | null>(null);
  const recent = useRef<{ code: string; at: number } | null>(null);
  const handler = useRef(onDetected);

  useEffect(() => {
    handler.current = onDetected;
  }, [onDetected]);

  useEffect(() => {
    setSupported(detectorCtor() !== null);
  }, []);

  const stop = useCallback(() => {
    if (timer.current) window.clearInterval(timer.current);
    timer.current = null;
    stream.current?.getTracks().forEach((track) => track.stop());
    stream.current = null;
    cameraState.open = false;
    setOpen(false);
  }, []);

  useEffect(() => stop, [stop]);

  const start = async () => {
    unlockAudio();
    const Ctor = detectorCtor();
    if (!Ctor) return;
    setFailure(null);
    setLast(null);
    cameraState.open = true;
    setOpen(true);
    try {
      const media = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "environment" }, audio: false });
      stream.current = media;
      if (video.current) {
        video.current.srcObject = media;
        await video.current.play().catch(() => undefined);
      }
      const detector = new Ctor();
      timer.current = window.setInterval(async () => {
        if (!video.current || video.current.readyState < 2) return;
        try {
          const found = await detector.detect(video.current);
          const code = found[0]?.rawValue?.trim();
          if (!code) return;
          const now = Date.now();
          if (recent.current && recent.current.code === code && now - recent.current.at < 2000) return;
          recent.current = { code, at: now };
          setLast(code);
          handler.current(code);
        } catch {
          /* bingkai berikutnya */
        }
      }, 250);
    } catch {
      setFailure("Kamera tidak bisa dibuka. Izinkan akses kamera di peramban, atau pakai pemindai.");
    }
  };

  if (!supported) return null;

  return (
    <>
      <button
        type="button"
        onClick={start}
        disabled={disabled}
        title="Pindai dengan kamera"
        className={cn(
          "inline-flex shrink-0 items-center justify-center gap-2 self-stretch rounded-lg bg-stone-100 px-3 text-sm text-stone-700 transition hover:bg-stone-200 disabled:opacity-50 lg:hidden",
          className,
        )}
      >
        <Icons.camera className="size-[18px] shrink-0" aria-hidden="true" />
        <span className="hidden sm:inline">Kamera</span>
        <span className="sr-only">Pindai dengan kamera</span>
      </button>
      {open
        ? createPortal(
            <div
              role="dialog"
              aria-modal="true"
              aria-label={title}
              className="fixed inset-0 z-[60] flex flex-col bg-stone-950"
              onKeyDown={(e) => {
                if (e.key === "Escape") stop();
              }}
            >
              <div className="flex items-start justify-between gap-3 px-4 py-3 pt-[max(0.75rem,env(safe-area-inset-top))] text-white">
                <div className="min-w-0">
                  <p className="text-base font-semibold">{title}</p>
                  {hint ? <p className="mt-0.5 text-xs text-white/70">{hint}</p> : null}
                </div>
                <button type="button" onClick={stop} className="inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-white/10 text-white hover:bg-white/20" aria-label="Tutup kamera">
                  <Icons.close className="size-5" />
                </button>
              </div>
              <div className="relative min-h-0 flex-1">
                <video ref={video} className="absolute inset-0 size-full object-cover" playsInline muted />
                <div className="pointer-events-none absolute inset-x-8 top-1/2 h-40 -translate-y-1/2 rounded-2xl ring-2 ring-white/70" aria-hidden="true" />
              </div>
              <div className="px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] text-sm text-white" aria-live="polite">
                {failure ? <p className="text-red-300">{failure}</p> : last ? <p>Terbaca: <span className="font-mono font-semibold">{last}</span></p> : <p className="text-white/70">Arahkan kamera ke barcode.</p>}
              </div>
            </div>,
            document.body,
          )
        : null}
    </>
  );
}
