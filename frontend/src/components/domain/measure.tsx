"use client";

import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import {
  DEFAULT_DIVISOR,
  formatVolume,
  formatWeight,
  volumeLabel,
  volumeUnit,
  VOLUME_TITLE,
  weightLabel,
  weightUnit,
  type MeasureTotal,
  type VolumeUnit,
  type WeightUnit,
} from "@/lib/measure";
import { cn } from "@/lib/utils";

/** Satuan tampil dari Pengaturan Modul > Barang & Stok. */
export function useMeasureUnits() {
  const { setting } = useSession();
  const volume: VolumeUnit = volumeUnit(setting("products.volume_unit"));
  const weight: WeightUnit = weightUnit(setting("products.weight_unit"));
  const divisor = Number(setting("products.volumetric_divisor")) || DEFAULT_DIVISOR;
  return {
    volume,
    weight,
    divisor,
    volumeTitle: VOLUME_TITLE[volume],
    volumeLabel: volumeLabel(volume),
    weightLabel: weightLabel(weight),
    v: (cbm: number | null | undefined) => formatVolume(cbm, volume),
    w: (kg: number | null | undefined) => formatWeight(kg, weight),
  };
}

/**
 * Ringkasan total berat & volume satu dokumen (Barang Masuk, PO, Pindah
 * Stok, Barang Keluar). Kosong bila tidak ada satu pun barang yang punya data.
 */
export function MeasureSummary({ total, title = "Berat & volume", className, hint }: { total?: MeasureTotal | null; title?: string; className?: string; hint?: string }) {
  const units = useMeasureUnits();
  if (!total || !total.lines) return null;
  const none = total.incomplete >= total.lines && total.weight_kg === 0 && total.cbm === 0;

  return (
    <section aria-label={title} className={cn("rounded-xl border border-line bg-white p-4", className)}>
      <div className="mb-3 flex items-center gap-2">
        <Icons.package className="size-4 text-stone-400" aria-hidden="true" />
        <h3 className="text-[13px] font-semibold text-ink">{title}</h3>
      </div>
      {none ? (
        <p className="text-xs text-stone-500">Barang di dokumen ini belum punya data berat dan ukuran. Isi di Master Barang agar total berat dan {units.volumeTitle.toLowerCase()} terhitung otomatis.</p>
      ) : (
        <>
          <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <Metric label="Berat total" value={units.w(total.weight_kg)} />
            <Metric label={`${units.volumeTitle} total`} value={units.v(total.cbm)} />
            <Metric label="Berat volumetrik" value={units.w(total.volumetric_kg)} hint={`P×L×T ÷ ${total.divisor || units.divisor}`} />
            <Metric label="Berat tagih kurir" value={units.w(total.chargeable_kg)} hint="Yang lebih besar" strong />
          </dl>
          {total.incomplete > 0 ? (
            <p className="mt-3 flex items-start gap-1.5 text-[11px] text-amber-700">
              <Icons.info className="mt-px size-3.5 shrink-0" aria-hidden="true" />
              {total.incomplete} dari {total.lines} baris belum punya berat atau ukuran lengkap, jadi totalnya masih kurang dari sebenarnya.
            </p>
          ) : hint ? (
            <p className="mt-3 text-[11px] text-stone-500">{hint}</p>
          ) : null}
        </>
      )}
    </section>
  );
}

function Metric({ label, value, hint, strong }: { label: string; value: string; hint?: string; strong?: boolean }) {
  return (
    <div className="min-w-0">
      <dt className="text-[11px] text-stone-500">{label}</dt>
      <dd className={cn("mt-0.5 text-sm tabular-nums", strong ? "font-semibold text-ink" : "font-medium text-stone-800")}>{value}</dd>
      {hint ? <dd className="text-[10px] text-stone-400">{hint}</dd> : null}
    </div>
  );
}
