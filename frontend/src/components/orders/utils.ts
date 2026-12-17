import type { BadgeTone } from "@/components/ui/badge";
import type { OrderStage } from "./types";

const TZ = "Asia/Jakarta";

function parts(value: string | Date | null | undefined): Record<string, string> | null {
  if (!value) return null;
  const date = value instanceof Date ? value : new Date(value);
  if (Number.isNaN(date.getTime())) return null;
  const out: Record<string, string> = {};
  new Intl.DateTimeFormat("en-GB", { timeZone: TZ, year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", hourCycle: "h23" })
    .formatToParts(date)
    .forEach((p) => {
      out[p.type] = p.value;
    });
  return out;
}

/** 16/12/2026 14:30 (zona gudang), seperti format d/m/Y H:i di Blade. */
export function dmyHm(value: string | null | undefined, fallback = "—"): string {
  const p = parts(value);
  return p ? `${p.day}/${p.month}/${p.year} ${p.hour}:${p.minute}` : fallback;
}

/** 16/12/2026 */
export function dmy(value: string | null | undefined, fallback = "—"): string {
  if (value && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
    const [y, m, d] = value.split("-");
    return `${d}/${m}/${y}`;
  }
  const p = parts(value);
  return p ? `${p.day}/${p.month}/${p.year}` : fallback;
}

/** Nilai untuk <input type="datetime-local"> dalam zona gudang. */
export function toLocalInput(value: string | Date | null | undefined): string {
  const p = parts(value);
  return p ? `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}` : "";
}

/** Akhir hari ini (23:59) untuk bawaan batas kirim. */
export function endOfTodayInput(): string {
  const p = parts(new Date());
  return p ? `${p.year}-${p.month}-${p.day}T23:59` : "";
}

/** YYYY-MM-DD di zona gudang. */
export function ymd(value: string | Date): string {
  const p = parts(value);
  return p ? `${p.year}-${p.month}-${p.day}` : "";
}

export function addDays(isoDate: string, days: number): string {
  const [y, m, d] = isoDate.split("-").map(Number);
  const date = new Date(Date.UTC(y, m - 1, d + days));
  return date.toISOString().slice(0, 10);
}

export const STAGE_LABELS: Record<OrderStage, string> = {
  "belum-qc": "Belum QC",
  "serah-terima": "Sudah QC",
  dikirim: "Dikirim",
  batal: "Dibatalkan",
};

export const STAGE_HINTS: Record<OrderStage, string> = {
  "belum-qc": "Pesanan sudah masuk tapi resi atau barangnya belum tuntas discan di QC Kemas.",
  "serah-terima": "QC kemas selesai: resi dan semua barang sudah discan. Paket menunggu discan di Serah Terima Paket saat diserahkan ke kurir.",
  dikirim: "Paket sudah discan di Serah Terima Paket (diserahkan ke kurir). Dokumen pengiriman disetujui dan stok sudah berkurang.",
  batal: "Pesanan batal. Jangan dikirim. Paket yang sudah dikemas atau sudah serah terima hanya bisa dibatalkan pada hari yang sama dengan QC kemasnya; stok paket yang sudah serah terima dikembalikan otomatis.",
};

export function stageTone(stage: string | null | undefined): BadgeTone {
  switch (stage) {
    case "belum-qc":
      return "warning";
    case "serah-terima":
      return "info";
    case "dikirim":
      return "success";
    case "batal":
      return "danger";
    default:
      return "neutral";
  }
}

export function toneOf(value: string | null | undefined): BadgeTone {
  const allowed: BadgeTone[] = ["neutral", "success", "warning", "danger", "info", "brand", "dark", "purple"];
  return allowed.includes(value as BadgeTone) ? (value as BadgeTone) : "neutral";
}

/** Keterangan sumber batas kirim (title di Blade). */
export function deadlineSource(order: { is_ship_by_locked?: boolean; ship_by_source: string | null; order_kind?: string }): string {
  if (order.is_ship_by_locked) {
    if (order.ship_by_source === "shopee") return "Batas kirim dari Shopee";
    if (order.ship_by_source === "marketplace") return "Batas kirim dari marketplace";
    return "Diubah manual";
  }
  if (order.order_kind === "Instan") return "Pengiriman Instan: harus dikirim hari yang sama";
  return "Belum ada batas kirim dari marketplace: waktu bayar + batas kirim cadangan (Pengaturan Modul)";
}

/** Hanya filter yang terisi (untuk dibawa ke aksi POST, seperti kolom tersembunyi di Blade). */
export function pickFilled(source: Record<string, string>, keys: readonly string[]): Record<string, string> {
  const out: Record<string, string> = {};
  keys.forEach((key) => {
    if (source[key]) out[key] = source[key];
  });
  return out;
}

export function percent(part: number, total: number): number {
  return total > 0 ? Math.floor((part * 100) / total) : 0;
}
