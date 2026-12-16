import type { BadgeTone } from "@/components/ui/badge";

/** Konstanta & pembantu PoDeadlineController untuk tampilan baru. */

export const DEADLINE_BUCKETS: Array<{ key: string; label: string; hint: string; bar: string; text: string }> = [
  { key: "overdue", label: "Lewat batas", hint: "Batas kirimnya sudah lewat dan resi belum dikirim. Kerjakan paling dulu.", bar: "bg-rose-500", text: "text-rose-700" },
  { key: "today", label: "Hari ini", hint: "Harus dikirim paling lambat hari ini pukul 23.59.", bar: "bg-amber-500", text: "text-amber-700" },
  { key: "tomorrow", label: "Besok", hint: "Harus dikirim paling lambat besok.", bar: "bg-yellow-400", text: "text-yellow-700" },
  { key: "soon", label: "2–3 hari lagi", hint: "Batas kirim lusa sampai 3 hari lagi.", bar: "bg-sky-500", text: "text-sky-700" },
  { key: "week", label: "4–7 hari lagi", hint: "Batas kirim 4 sampai 7 hari lagi.", bar: "bg-sky-300", text: "text-sky-700" },
  { key: "later", label: "Lebih dari 7 hari", hint: "Batas kirim lebih dari seminggu lagi.", bar: "bg-emerald-400", text: "text-emerald-700" },
  { key: "missing", label: "Belum ada batas", hint: "Belum bisa dihitung: produknya belum punya lama PO di menu Lama PO.", bar: "bg-stone-300", text: "text-stone-600" },
];

export const DEADLINE_KINDS = [
  { value: "po", label: "Pre Order", title: "Resi yang ditandai Pre-order di berkas TikTok, atau produknya punya lama PO lebih dari 0 hari." },
  { value: "semua", label: "Semua resi", title: "Semua resi yang belum dikirim, termasuk pesanan Normal (ready stock)." },
];

export const DEADLINE_STAGES = [
  { value: "", label: "Semua belum dikirim" },
  { value: "belum-qc", label: "Belum QC" },
  { value: "serah-terima", label: "Sudah QC" },
];

/** Kunci yang dibawa antar halaman Tenggat PO. */
export const DEADLINE_CARRY = ["jenis", "tahap", "store", "courier"] as const;

/** PoDeadlineController::status() / statusVariant(). */
export function deadlineStatus(stockStatus: string | null | undefined): { label: string; tone: BadgeTone } {
  switch (stockStatus) {
    case "siap":
      return { label: "Siap dikemas", tone: "success" };
    case "menunggu":
      return { label: "Menunggu stok", tone: "warning" };
    case "sku":
      return { label: "SKU tidak dikenal", tone: "danger" };
    default:
      return { label: "Sudah QC", tone: "info" };
  }
}

/** PoDeadlineController::relative(): "lewat 3 jam", "sisa 5 jam", "2 hari lagi". */
export function relativeDeadline(shipBy: string | null | undefined, now: string | Date): string {
  if (!shipBy) return "";
  const target = new Date(shipBy).getTime();
  const current = (now instanceof Date ? now : new Date(now)).getTime();
  const minutes = Math.floor(Math.abs(current - target) / 60000);
  const span = minutes < 60 ? `${Math.max(1, minutes)} menit` : minutes < 60 * 24 ? `${Math.floor(minutes / 60)} jam` : `${Math.floor(minutes / (60 * 24))} hari`;
  return target < current ? `lewat ${span}` : `sisa ${span}`;
}

export function poDaysLabel(poDays: number | null | undefined): string {
  if (poDays === null || poDays === undefined) return "—";
  return poDays === 0 ? "Siap stok" : `${poDays} hari`;
}

/** Tanggal Y-m-d dari nilai ISO yang sudah memakai zona aplikasi (Asia/Jakarta). */
export function isoDay(value: string): string {
  return value.slice(0, 10);
}

function utc(day: string): Date {
  return new Date(`${day}T00:00:00Z`);
}

export function diffDays(from: string, to: string): number {
  return Math.round((utc(to).getTime() - utc(from).getTime()) / 86_400_000);
}

export function shiftDay(day: string, days: number): string {
  const date = utc(day);
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}

/** "Hari ini", "Besok", "Kemarin", "3 hari lalu", "2 hari lagi". */
export function dayLabel(day: string, today: string): string {
  const diff = diffDays(today, day);
  if (diff === 0) return "Hari ini";
  if (diff === 1) return "Besok";
  if (diff === -1) return "Kemarin";
  return diff < 0 ? `${Math.abs(diff)} hari lalu` : `${diff} hari lagi`;
}

const fmt = (options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat("id-ID", { ...options, timeZone: "UTC" });
const LONG_DAY = fmt({ weekday: "long", day: "2-digit", month: "short", year: "numeric" });
const SHORT_DAY = fmt({ weekday: "short", day: "2-digit", month: "short", year: "numeric" });
const DAY_MONTH_YEAR = fmt({ day: "2-digit", month: "short", year: "numeric" });
const MONTH_YEAR = fmt({ month: "long", year: "numeric" });

/** "Rabu, 16 Des 2026" (l, d M Y). */
export function longDay(day: string): string {
  return LONG_DAY.format(utc(day));
}

/** "Rab, 16 Des 2026" (D, d M Y). */
export function shortDay(day: string): string {
  return SHORT_DAY.format(utc(day));
}

/** "16 Des 2026". */
export function dayMonthYear(day: string): string {
  return DAY_MONTH_YEAR.format(utc(day));
}

/** "Desember 2026". */
export function monthYear(day: string): string {
  return MONTH_YEAR.format(utc(day));
}

const JKT = (options: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat("id-ID", { ...options, hour12: false, timeZone: "Asia/Jakarta" });
const DM_HM = JKT({ day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" });
const DMY_HM = JKT({ day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
const HM = JKT({ hour: "2-digit", minute: "2-digit" });

const clean = (text: string) => text.replace(/\./g, ":").replace(/,/g, "");

/** "14 Des 12:28" (d M H:i). */
export function dayMonthTime(value: string | null | undefined): string {
  return value ? clean(DM_HM.format(new Date(value))) : "—";
}

/** "16 Des 2026 12:28" (d M Y H:i). */
export function dateTimeLong(value: string | null | undefined): string {
  return value ? clean(DMY_HM.format(new Date(value))) : "—";
}

/** "12:28" (H:i). */
export function timeOnly(value: string | null | undefined): string {
  return value ? HM.format(new Date(value)).replace(".", ":") : "";
}
