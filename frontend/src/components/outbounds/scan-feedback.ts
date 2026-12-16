/**
 * Bunyi dan getar hasil scan (port resources/js/feedback.js).
 *
 * Gelombang kotak dan frekuensi tinggi supaya tetap terdengar di gudang yang
 * bising. Bunyinya dibuat langsung dengan Web Audio, tanpa berkas suara.
 */
export type ScanSound = "resi" | "item" | "complete" | "rejected" | "error";

const TONES: Record<ScanSound, Array<{ hz: number; ms: number }>> = {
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

const BUZZ: Record<ScanSound, number[]> = {
  resi: [60],
  item: [35],
  complete: [50, 70, 50],
  rejected: [90, 70, 90],
  error: [120, 80, 120, 80, 120],
};

const VOLUME = 0.45;

let context: AudioContext | null = null;

/** Peramban baru mengizinkan suara setelah ada sentuhan/ketukan pengguna. */
export function unlockAudio() {
  try {
    const Ctor = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    if (!Ctor) return;
    context ??= new Ctor();
    if (context.state === "suspended") void context.resume();
  } catch {
    // Suara hanya pelengkap: tanpa audio, scan tetap jalan.
  }
}

export function beep(kind: ScanSound) {
  const tones = TONES[kind] ?? TONES.item;
  try {
    unlockAudio();
    if (!context) return;
    let at = context.currentTime;
    for (const { hz, ms } of tones) {
      const seconds = ms / 1000;
      if (hz > 0) {
        const oscillator = context.createOscillator();
        const gain = context.createGain();
        oscillator.type = "square";
        oscillator.frequency.value = hz;
        gain.gain.setValueAtTime(0.0001, at);
        gain.gain.exponentialRampToValueAtTime(VOLUME, at + 0.012);
        gain.gain.setValueAtTime(VOLUME, at + seconds - 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, at + seconds);
        oscillator.connect(gain).connect(context.destination);
        oscillator.start(at);
        oscillator.stop(at + seconds);
      }
      at += seconds;
    }
  } catch {
    // Abaikan.
  }
}

export function vibrate(kind: ScanSound) {
  try {
    navigator.vibrate?.(BUZZ[kind] ?? BUZZ.item);
  } catch {
    // Abaikan.
  }
}

/** Bunyi + getar sekaligus. */
export function signal(kind: ScanSound) {
  beep(kind);
  vibrate(kind);
}

/** Jam scan untuk riwayat, "14:05:09". */
export function timestamp(): string {
  return new Date().toLocaleTimeString("id-ID", { hour: "2-digit", minute: "2-digit", second: "2-digit" });
}

/** Penanda bersama: selama kamera terbuka, kolom kode tidak direbut fokusnya. */
export const cameraState = { open: false };

/** Pesan galat scan dari Laravel: errors.code[0] atau message. */
export function scanError(error: unknown, fallback = "Scan gagal diproses."): string {
  const e = error as { errors?: Record<string, string[]>; message?: string } | null;
  return e?.errors?.code?.[0] ?? e?.message ?? fallback;
}
