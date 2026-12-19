/**
 * Berat, volume, dan berat volumetrik (docs/BERAT-DIMENSI.md).
 *
 * Server menyimpan berat dalam gram dan ukuran dalam cm, dan mengirim total
 * dalam kg dan m³ (CBM). Satuan tampilan mengikuti Pengaturan Modul
 * (products.volume_unit dan products.weight_unit).
 */

export type VolumeUnit = "cbm" | "liter" | "cm3" | "cft";
export type WeightUnit = "kg" | "gram" | "ton";

export const DEFAULT_DIVISOR = 6000;

/** Faktor dari m³ ke satuan tampil. */
const VOLUME: Record<VolumeUnit, { factor: number; label: string; digits: number }> = {
  cbm: { factor: 1, label: "m³", digits: 3 },
  liter: { factor: 1000, label: "L", digits: 1 },
  cm3: { factor: 1_000_000, label: "cm³", digits: 0 },
  cft: { factor: 35.3146667, label: "ft³", digits: 2 },
};

/** Faktor dari kg ke satuan tampil. */
const WEIGHT: Record<WeightUnit, { factor: number; label: string; digits: number }> = {
  kg: { factor: 1, label: "kg", digits: 2 },
  gram: { factor: 1000, label: "g", digits: 0 },
  ton: { factor: 0.001, label: "ton", digits: 3 },
};

export const VOLUME_TITLE: Record<VolumeUnit, string> = { cbm: "CBM", liter: "Volume", cm3: "Volume", cft: "Volume" };

export function volumeUnit(value: unknown): VolumeUnit {
  return typeof value === "string" && value in VOLUME ? (value as VolumeUnit) : "cbm";
}

export function weightUnit(value: unknown): WeightUnit {
  return typeof value === "string" && value in WEIGHT ? (value as WeightUnit) : "kg";
}

function fmt(value: number, digits: number): string {
  // Angka kecil tetap terbaca (0,0025 m³), angka besar tidak berekor.
  if (value !== 0 && Math.abs(value) < 1) return new Intl.NumberFormat("id-ID", { maximumSignificantDigits: 3 }).format(value);
  return new Intl.NumberFormat("id-ID", { maximumFractionDigits: digits }).format(value);
}

/** Volume dalam m³ ke teks satuan tampil, mis. "0,125 m³" atau "125 L". */
export function formatVolume(cbm: number | null | undefined, unit: VolumeUnit = "cbm"): string {
  if (cbm === null || cbm === undefined || !Number.isFinite(cbm)) return "-";
  const u = VOLUME[unit];
  return `${fmt(cbm * u.factor, u.digits)} ${u.label}`;
}

/** Berat dalam kg ke teks satuan tampil. */
export function formatWeight(kg: number | null | undefined, unit: WeightUnit = "kg"): string {
  if (kg === null || kg === undefined || !Number.isFinite(kg)) return "-";
  const u = WEIGHT[unit];
  return `${fmt(kg * u.factor, u.digits)} ${u.label}`;
}

export const volumeLabel = (unit: VolumeUnit) => VOLUME[unit].label;
export const weightLabel = (unit: WeightUnit) => WEIGHT[unit].label;

/** Isian kapasitas dalam satuan tampil → m³ / kg untuk disimpan. */
export const volumeToCbm = (value: number, unit: VolumeUnit) => value / VOLUME[unit].factor;
export const cbmToVolume = (cbm: number, unit: VolumeUnit) => cbm * VOLUME[unit].factor;
export const weightToKg = (value: number, unit: WeightUnit) => value / WEIGHT[unit].factor;
export const kgToWeight = (kg: number, unit: WeightUnit) => kg * WEIGHT[unit].factor;

/** m³ dari P×L×T cm; null bila salah satu kosong. */
export function cbmOf(length: unknown, width: unknown, height: unknown): number | null {
  const l = Number(length);
  const w = Number(width);
  const h = Number(height);
  return l > 0 && w > 0 && h > 0 ? (l * w * h) / 1_000_000 : null;
}

/** Berat volumetrik (kg) dari m³. */
export function volumetricKg(cbm: number | null, divisor: number = DEFAULT_DIVISOR): number | null {
  return cbm === null ? null : (cbm * 1_000_000) / (divisor > 0 ? divisor : DEFAULT_DIVISOR);
}

/** Total yang dikirim server (App\Support\Measure::total). */
export interface MeasureTotal {
  weight_kg: number;
  cbm: number;
  volumetric_kg: number;
  chargeable_kg: number;
  lines: number;
  incomplete: number;
  divisor: number;
}
