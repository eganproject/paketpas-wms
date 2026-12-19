"use client";

import { useMeasureUnits } from "@/components/domain/measure";
import { cn } from "@/lib/utils";
import type { LocationCapacityInfo } from "./types";

const TONE: Record<LocationCapacityInfo["state"], string> = {
  unlimited: "bg-stone-300",
  ok: "bg-emerald-500",
  nearly_full: "bg-amber-500",
  over: "bg-red-500",
};

/** Batang persen terisi rak (kapasitas CBM/kg). Strip bila rak tanpa batas. */
export function CapacityMeter({ capacity, compact = false }: { capacity?: LocationCapacityInfo; compact?: boolean }) {
  const units = useMeasureUnits();
  if (!capacity || capacity.percent === null) {
    return <span className="text-xs text-stone-400">{compact ? "—" : "Tanpa batas kapasitas"}</span>;
  }
  const title = [
    capacity.max_cbm ? `${units.v(capacity.cbm)} dari ${units.v(capacity.max_cbm)}` : null,
    capacity.max_weight_kg ? `${units.w(capacity.weight_kg)} dari ${units.w(capacity.max_weight_kg)}` : null,
    capacity.incomplete ? `${capacity.incomplete} SKU tanpa berat/ukuran tidak terhitung` : null,
  ]
    .filter(Boolean)
    .join(" · ");
  return (
    <span className={cn("inline-flex items-center gap-2", compact ? "w-24" : "w-full")} title={title}>
      <span className="h-1.5 flex-1 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
        <span className={cn("block h-full rounded-full", TONE[capacity.state])} style={{ width: `${Math.min(100, capacity.percent)}%` }} />
      </span>
      <span className={cn("tabular text-xs font-medium", capacity.state === "over" ? "text-red-600" : capacity.state === "nearly_full" ? "text-amber-700" : "text-stone-700")}>
        {capacity.percent}%{capacity.incomplete ? "*" : ""}
      </span>
    </span>
  );
}

/** Rincian kapasitas di detail lokasi. */
export function CapacityDetail({ capacity }: { capacity?: LocationCapacityInfo }) {
  const units = useMeasureUnits();
  if (!capacity) return null;
  return (
    <div className="space-y-2">
      <CapacityMeter capacity={capacity} />
      <dl className="grid grid-cols-2 gap-2 text-xs">
        <div>
          <dt className="text-stone-500">{units.volumeTitle} terisi</dt>
          <dd className="font-medium text-ink tabular-nums">
            {units.v(capacity.cbm)}
            {capacity.max_cbm ? <span className="text-stone-500"> / {units.v(capacity.max_cbm)}</span> : null}
          </dd>
        </div>
        <div>
          <dt className="text-stone-500">Berat terisi</dt>
          <dd className="font-medium text-ink tabular-nums">
            {units.w(capacity.weight_kg)}
            {capacity.max_weight_kg ? <span className="text-stone-500"> / {units.w(capacity.max_weight_kg)}</span> : null}
          </dd>
        </div>
      </dl>
      {capacity.incomplete ? <p className="text-[11px] text-amber-700">{capacity.incomplete} SKU di rak ini belum punya berat/ukuran, jadi isinya belum terhitung penuh.</p> : null}
    </div>
  );
}
