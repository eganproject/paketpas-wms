const numberFormat = new Intl.NumberFormat("id-ID");
const rupiahFormat = new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", maximumFractionDigits: 0 });
const TZ = "Asia/Jakarta";

export function toNumber(value: unknown): number | null {
  if (value === null || value === undefined || value === "") return null;
  const n = typeof value === "number" ? value : Number(value);
  return Number.isFinite(n) ? n : null;
}

export function formatNumber(value: unknown, fallback = "0"): string {
  const n = toNumber(value);
  return n === null ? fallback : numberFormat.format(n);
}

export function formatRupiah(value: unknown, fallback = "-"): string {
  const n = toNumber(value);
  return n === null ? fallback : rupiahFormat.format(Math.round(n)).replace(/\s/g, " ");
}

/** Rupiah ringkas: Rp 2,84 jt / Rp 1,2 M. */
export function formatRupiahShort(value: unknown): string {
  const n = toNumber(value) ?? 0;
  const abs = Math.abs(n);
  const fmt = (v: number, unit: string) => `Rp ${new Intl.NumberFormat("id-ID", { maximumFractionDigits: 2 }).format(v)} ${unit}`;
  if (abs >= 1e12) return fmt(n / 1e12, "T");
  if (abs >= 1e9) return fmt(n / 1e9, "M");
  if (abs >= 1e6) return fmt(n / 1e6, "jt");
  return formatRupiah(n);
}

export function formatPercent(value: unknown, digits = 0): string {
  const n = toNumber(value);
  return n === null ? "-" : `${new Intl.NumberFormat("id-ID", { maximumFractionDigits: digits }).format(n)}%`;
}

function toDate(value: unknown): Date | null {
  if (!value) return null;
  if (value instanceof Date) return value;
  if (typeof value === "string" || typeof value === "number") {
    // "2026-12-15" dibaca sebagai tanggal lokal, bukan UTC.
    const d = typeof value === "string" && /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(`${value}T00:00:00+07:00`) : new Date(value);
    return Number.isNaN(d.getTime()) ? null : d;
  }
  return null;
}

export function formatDate(value: unknown, fallback = "-"): string {
  const d = toDate(value);
  return d ? new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", year: "numeric", timeZone: TZ }).format(d) : fallback;
}

export function formatDateTime(value: unknown, fallback = "-"): string {
  const d = toDate(value);
  return d
    ? new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit", timeZone: TZ }).format(d)
    : fallback;
}

export function formatTime(value: unknown, fallback = "-"): string {
  const d = toDate(value);
  return d ? new Intl.DateTimeFormat("id-ID", { hour: "2-digit", minute: "2-digit", timeZone: TZ }).format(d) : fallback;
}

/** "baru saja", "5 menit lalu", "kemarin", lalu tanggal. */
export function formatRelative(value: unknown, now: Date = new Date()): string {
  const d = toDate(value);
  if (!d) return "-";
  const seconds = Math.round((now.getTime() - d.getTime()) / 1000);
  if (seconds < 60) return "baru saja";
  if (seconds < 3600) return `${Math.floor(seconds / 60)} menit lalu`;
  if (seconds < 86400) return `${Math.floor(seconds / 3600)} jam lalu`;
  if (seconds < 172800) return "kemarin";
  if (seconds < 7 * 86400) return `${Math.floor(seconds / 86400)} hari lalu`;
  return formatDate(d);
}

/** Tanggal hari ini di Asia/Jakarta, format YYYY-MM-DD. */
export function todayIso(): string {
  return new Intl.DateTimeFormat("en-CA", { timeZone: TZ }).format(new Date());
}

/**
 * Nilai untuk <input type="date">: tanggal di Asia/Jakarta (YYYY-MM-DD).
 * Server mengirim kolom tanggal sebagai "2026-12-16" dan waktu sebagai
 * "2026-12-16T06:30:00+07:00"; keduanya menjadi "2026-12-16".
 */
export function dateInputValue(value: unknown): string {
  if (typeof value === "string" && /^\d{4}-\d{2}-\d{2}$/.test(value)) return value;
  const d = toDate(value);
  return d ? new Intl.DateTimeFormat("en-CA", { timeZone: TZ }).format(d) : "";
}
