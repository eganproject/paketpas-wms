"use client";

import { useMeasureUnits } from "@/components/domain/measure";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { cbmOf, volumetricKg } from "@/lib/measure";

/** Kolom berat & ukuran di master barang (docs/BERAT-DIMENSI.md). */
export const MEASURE_FIELDS = ["weight_grams", "length_cm", "width_cm", "height_cm", "carton_weight_grams", "carton_length_cm", "carton_width_cm", "carton_height_cm"] as const;
export type MeasureField = (typeof MEASURE_FIELDS)[number];
export type MeasureValues = Record<MeasureField, string>;

export function initMeasures(source?: Partial<Record<MeasureField, number | string | null>> | null): MeasureValues {
  return Object.fromEntries(MEASURE_FIELDS.map((field) => [field, source?.[field] ? String(source[field]) : ""])) as MeasureValues;
}

/** Ringkasan satu set ukuran: volume, berat volumetrik, dan berat tagih. */
export function useMeasureSummary(grams: string, l: string, w: string, h: string) {
  const units = useMeasureUnits();
  const cbm = cbmOf(l, w, h);
  const weight = Number(grams) > 0 ? Number(grams) / 1000 : null;
  const volumetric = volumetricKg(cbm, units.divisor);
  const chargeable = weight === null && volumetric === null ? null : Math.max(weight ?? 0, volumetric ?? 0);
  return { units, cbm, weight, volumetric, chargeable };
}

function SizeInputs({ prefix, values, onChange, error, label }: { prefix: "" | "carton_"; values: MeasureValues; onChange: (field: MeasureField, value: string) => void; error: (key: string) => string | undefined; label: string }) {
  const sides = [
    [`${prefix}length_cm`, "P"],
    [`${prefix}width_cm`, "L"],
    [`${prefix}height_cm`, "T"],
  ] as const;
  const message = sides.map(([field]) => error(field)).find(Boolean);
  return (
    <Field label={label} error={message} hint="Panjang × Lebar × Tinggi, dalam cm.">
      <div className="grid grid-cols-3 gap-2">
        {sides.map(([field, short]) => (
          <div key={field} className="relative">
            <Input
              type="number"
              min={1}
              inputMode="numeric"
              value={values[field as MeasureField]}
              onChange={(e) => onChange(field as MeasureField, e.target.value)}
              aria-label={`${short === "P" ? "Panjang" : short === "L" ? "Lebar" : "Tinggi"}${prefix ? " koli" : ""} (cm)`}
              placeholder={short}
              className="pr-8 text-right tabular"
            />
            <span className="pointer-events-none absolute inset-y-0 right-2.5 flex items-center text-[11px] text-stone-400">cm</span>
          </div>
        ))}
      </div>
    </Field>
  );
}

function SummaryLine({ grams, l, w, h, estimated }: { grams: string; l: string; w: string; h: string; estimated?: string | null }) {
  const { units, cbm, volumetric, chargeable } = useMeasureSummary(grams, l, w, h);
  if (cbm === null && chargeable === null) {
    return estimated ? <p className="text-[11px] text-stone-500">{estimated}</p> : null;
  }
  return (
    <dl className="grid grid-cols-3 gap-2 rounded-lg bg-stone-50 px-3 py-2 text-[11px]">
      <div>
        <dt className="text-stone-500">{units.volumeTitle}</dt>
        <dd className="font-medium text-ink tabular-nums">{units.v(cbm)}</dd>
      </div>
      <div>
        <dt className="text-stone-500">Volumetrik</dt>
        <dd className="font-medium text-ink tabular-nums">{units.w(volumetric)}</dd>
      </div>
      <div>
        <dt className="text-stone-500">Berat tagih</dt>
        <dd className="font-semibold text-ink tabular-nums">{units.w(chargeable)}</dd>
      </div>
    </dl>
  );
}

/**
 * Isian berat & ukuran per satuan, dan per koli bila barang diterima per
 * koli. Paket bundling hanya punya ukuran sendiri (opsional): kosong berarti
 * dihitung dari isinya.
 */
export function MeasurementFields({
  values,
  onChange,
  error,
  unit,
  unitsPerCarton,
  isBundle = false,
}: {
  values: MeasureValues;
  onChange: (field: MeasureField, value: string) => void;
  error: (key: string) => string | undefined;
  unit: string;
  unitsPerCarton?: string;
  isBundle?: boolean;
}) {
  const per = Number(unitsPerCarton) || 0;
  const unitLabel = unit || "pcs";
  return (
    <div className="space-y-5">
      <div className="space-y-3">
        <p className="text-[13px] font-medium text-stone-700">{isBundle ? "Per paket (opsional)" : `Per ${unitLabel}`}</p>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-[10rem_1fr]">
          <Field label="Berat" error={error("weight_grams")} hint="Dengan kemasan.">
            <div className="relative">
              <Input type="number" min={1} inputMode="numeric" value={values.weight_grams} onChange={(e) => onChange("weight_grams", e.target.value)} placeholder="mis. 250" className="pr-7 text-right tabular" aria-label="Berat (gram)" />
              <span className="pointer-events-none absolute inset-y-0 right-2.5 flex items-center text-[11px] text-stone-400">g</span>
            </div>
          </Field>
          <SizeInputs prefix="" values={values} onChange={onChange} error={error} label="Ukuran" />
        </div>
        <SummaryLine grams={values.weight_grams} l={values.length_cm} w={values.width_cm} h={values.height_cm} estimated={isBundle ? "Kosong: berat dan ukuran paket dihitung dari barang isinya." : null} />
      </div>
      {!isBundle ? (
        <div className="space-y-3 border-t border-line pt-4">
          <p className="text-[13px] font-medium text-stone-700">
            Per koli {per ? <span className="font-normal text-stone-500">(isi {per} {unitLabel})</span> : null}
          </p>
          {per ? (
            <>
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-[10rem_1fr]">
                <Field label="Berat koli" error={error("carton_weight_grams")} hint="Koli penuh.">
                  <div className="relative">
                    <Input type="number" min={1} inputMode="numeric" value={values.carton_weight_grams} onChange={(e) => onChange("carton_weight_grams", e.target.value)} placeholder="mis. 6500" className="pr-7 text-right tabular" aria-label="Berat koli (gram)" />
                    <span className="pointer-events-none absolute inset-y-0 right-2.5 flex items-center text-[11px] text-stone-400">g</span>
                  </div>
                </Field>
                <SizeInputs prefix="carton_" values={values} onChange={onChange} error={error} label="Ukuran luar koli" />
              </div>
              <SummaryLine
                grams={values.carton_weight_grams}
                l={values.carton_length_cm}
                w={values.carton_width_cm}
                h={values.carton_height_cm}
                estimated={`Kosong: diperkirakan ${per} × berat & ukuran per ${unitLabel}.`}
              />
            </>
          ) : (
            <p className="text-xs text-stone-500">Isi dulu &quot;Isi per Koli&quot; bila barang ini diterima per koli, lalu berat dan ukuran kolinya bisa diisi.</p>
          )}
        </div>
      ) : null}
    </div>
  );
}
