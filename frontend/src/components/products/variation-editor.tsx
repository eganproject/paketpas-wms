"use client";

import { useEffect, useMemo, useState, type ClipboardEvent, type ComponentProps } from "react";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input, MoneyInput, Select } from "@/components/ui/input";
import { initMeasures, MEASURE_FIELDS } from "@/components/products/measurements";
import { formatNumber } from "@/lib/format";
import type { ValidationErrors } from "@/lib/types";
import { cn } from "@/lib/utils";

/*
 * Editor variasi bergaya Seller Centre marketplace:
 *
 *   1. Tulis nama variasi (Warna, Ukuran) lalu opsinya satu per satu. Kotak
 *      kosong di ujung selalu siap untuk opsi berikutnya; menempel "S, M, L"
 *      langsung menjadi tiga opsi.
 *   2. Tabel kombinasi terbentuk otomatis, dikelompokkan per opsi variasi 1
 *      beserta fotonya.
 *   3. "Atur sekaligus" mengisi stok minimum, isi per koli, lokasi, dan HPP
 *      ke semua baris atau ke satu opsi saja.
 *
 * Baris disimpan per pasangan opsi (bukan per teks), jadi mengganti nama
 * opsi "Merah" menjadi "Maroon" tetap memakai SKU dan stok yang sama.
 */

export interface OptionItem {
  uid: number;
  value: string;
  /** Nilai saat dimuat, untuk membawa foto lama saat opsinya diganti nama. */
  original: string | null;
  image: File | null;
  imageUrl: string | null;
  removeImage: boolean;
}

export interface Tier {
  name: string;
  options: OptionItem[];
}

export interface RowValues {
  id: number | null;
  sku: string;
  barcode: string;
  location: string;
  min_stock: string;
  units_per_carton: string;
  cost: string;
  enabled: boolean;
  stock: number | null;
  /** Berat (gram) & ukuran (cm) per satuan dan per koli. */
  weight_grams: string;
  length_cm: string;
  width_cm: string;
  height_cm: string;
  carton_weight_grams: string;
  carton_length_cm: string;
  carton_width_cm: string;
  carton_height_cm: string;
}

export interface ExistingVariant {
  id: number;
  option1: string | null;
  option2: string | null;
  sku: string;
  barcode: string | null;
  location: string | null;
  min_stock: number;
  units_per_carton: number | null;
  cost: number | string | null;
  stock: number;
  is_active: boolean;
  weight_grams?: number | null;
  length_cm?: number | null;
  width_cm?: number | null;
  height_cm?: number | null;
  carton_weight_grams?: number | null;
  carton_length_cm?: number | null;
  carton_width_cm?: number | null;
  carton_height_cm?: number | null;
}

export interface VariationOptions {
  option1: Array<{ value: string; image_url?: string | null }>;
  option2: Array<{ value: string }>;
}

export interface VariationState {
  tiers: Tier[];
  rows: Record<string, RowValues>;
  skuPrefix: string;
  existing: ExistingVariant[];
  /** Struktur awal (jumlah variasi) untuk memberi peringatan saat diubah. */
  initialTiers: number;
}

export interface Combo {
  key: string;
  o1: OptionItem;
  o2: OptionItem | null;
  row: RowValues;
  /** Saran SKU bila kolom SKU dibiarkan kosong. */
  suggestion: string;
}

export const NAME_SUGGESTIONS = ["Warna", "Ukuran", "Model", "Motif", "Ukuran Sepatu", "Isi", "Rasa", "Tipe"];
const MAX_COMBINATIONS = 200;

let uid = 0;
const nextUid = () => ++uid;

function option(value = "", imageUrl: string | null = null, original: string | null = null): OptionItem {
  return { uid: nextUid(), value, original, image: null, imageUrl, removeImage: false };
}

const norm = (value: string | null | undefined) => (value ?? "").trim().toLowerCase();
const labelKey = (o1: string | null | undefined, o2: string | null | undefined) => `${norm(o1)}|${norm(o2)}`;

/**
 * Selalu ada satu kotak kosong di ujung daftar opsi. Opsi yang dikosongkan
 * di tengah tidak dibuang, supaya mengetik ulang namanya tetap memakai baris
 * (dan SKU) yang sama.
 */
function withTrailing(options: OptionItem[]): OptionItem[] {
  const last = options[options.length - 1];
  return last && last.value.trim() === "" ? options : [...options, option()];
}

/** Potongan SKU: huruf/angka saja, huruf besar, maksimal 12 karakter. */
export function skuCode(value: string): string {
  return value
    .normalize("NFKD")
    .replace(/[^A-Za-z0-9]+/g, "")
    .toUpperCase()
    .slice(0, 12);
}

/** Pecah "Merah, Biru; Hitam" tanpa duplikat (abaikan besar-kecil huruf). */
export function splitValues(text: string): string[] {
  const seen = new Set<string>();
  return text
    .split(/[,;\n\t]/)
    .map((value) => value.trim())
    .filter((value) => {
      const key = value.toLowerCase();
      if (value === "" || seen.has(key)) return false;
      seen.add(key);
      return true;
    });
}

function blankRow(): RowValues {
  return { id: null, sku: "", barcode: "", location: "", min_stock: "0", units_per_carton: "", cost: "", enabled: true, stock: null, ...initMeasures() };
}

function rowFromVariant(variant: ExistingVariant, enabled: boolean): RowValues {
  return {
    id: variant.id,
    sku: variant.sku,
    barcode: variant.barcode ?? "",
    location: variant.location ?? "",
    min_stock: String(variant.min_stock ?? 0),
    units_per_carton: variant.units_per_carton ? String(variant.units_per_carton) : "",
    cost: variant.cost !== null && variant.cost !== undefined && variant.cost !== "" ? String(Math.round(Number(variant.cost))) : "",
    enabled,
    stock: variant.stock,
    ...initMeasures(variant),
  };
}

const comboKey = (o1: OptionItem, o2: OptionItem | null) => `${o1.uid}|${o2?.uid ?? 0}`;

/**
 * Keadaan awal editor. Untuk produk yang sudah ada, setiap kombinasi diisi
 * dari varian lamanya; kombinasi yang belum pernah dibuat dimulai mati, jadi
 * membuka lalu menyimpan form tidak pernah membuat SKU baru diam-diam.
 */
export function initVariation({
  option1Name = "Warna",
  option2Name = null,
  options,
  variants = [],
}: {
  option1Name?: string;
  option2Name?: string | null;
  options?: VariationOptions;
  variants?: ExistingVariant[];
} = {}): VariationState {
  const tier1: Tier = { name: option1Name, options: withTrailing((options?.option1 ?? []).map((o) => option(o.value, o.image_url ?? null, o.value))) };
  const tiers: Tier[] = [tier1];
  if (option2Name) tiers.push({ name: option2Name, options: withTrailing((options?.option2 ?? []).map((o) => option(o.value, null, o.value))) });

  const rows: Record<string, RowValues> = {};
  if (variants.length) {
    const byLabel = new Map(variants.map((variant) => [labelKey(variant.option1, option2Name ? variant.option2 : null), variant]));
    for (const o1 of tier1.options.filter((o) => o.value.trim())) {
      const seconds = tiers[1] ? tiers[1].options.filter((o) => o.value.trim()) : [null];
      for (const o2 of seconds) {
        const variant = byLabel.get(labelKey(o1.value, o2?.value));
        rows[comboKey(o1, o2)] = variant ? rowFromVariant(variant, variant.is_active) : { ...blankRow(), enabled: false };
      }
    }
  }

  return { tiers, rows, skuPrefix: commonSkuPrefix(variants.map((v) => v.sku)), existing: variants, initialTiers: variants.length ? tiers.length : 0 };
}

/** Awalan SKU bersama varian lama, mis. ["KOV-HITAM-M", "KOV-PUTIH-L"] → "KOV". */
export function commonSkuPrefix(skus: string[]): string {
  if (skus.length < 2) return skus.length === 1 && skus[0].includes("-") ? skus[0].split("-")[0] : "";
  let prefix = skus[0];
  for (const sku of skus.slice(1)) while (!sku.startsWith(prefix)) prefix = prefix.slice(0, -1);
  const cut = prefix.lastIndexOf("-");
  return cut > 0 ? prefix.slice(0, cut) : "";
}

/** Semua kombinasi opsi yang terisi, beserta isian barisnya. */
export function combos(state: VariationState): Combo[] {
  const [tier1, tier2] = state.tiers;
  const first = tier1.options.filter((o) => o.value.trim());
  const second: Array<OptionItem | null> = tier2 ? tier2.options.filter((o) => o.value.trim()) : [null];
  const byLabel = new Map(state.existing.map((variant) => [labelKey(variant.option1, tier2 ? variant.option2 : null), variant]));
  const prefix = skuCode(state.skuPrefix);

  return first.flatMap((o1) =>
    second.map((o2) => {
      const key = comboKey(o1, o2);
      // Opsi yang dihapus lalu ditulis lagi memakai SKU lamanya.
      const existing = byLabel.get(labelKey(o1.value, o2?.value));
      const row = state.rows[key] ?? (existing ? rowFromVariant(existing, true) : blankRow());
      const suggestion = [prefix, skuCode(o1.value), o2 ? skuCode(o2.value) : null].filter(Boolean).join("-");
      return { key, o1, o2, row, suggestion };
    }),
  );
}

/** Varian lama yang opsinya sudah tidak ada di daftar: akan/sudah nonaktif. */
export function orphanVariants(state: VariationState): ExistingVariant[] {
  const used = new Set(
    combos(state)
      .map((combo) => combo.row.id)
      .filter(Boolean),
  );
  return state.existing.filter((variant) => !used.has(variant.id));
}

/** Galat sisi klien sebelum dikirim. */
export function variationProblems(state: VariationState): string[] {
  const problems: string[] = [];
  state.tiers.forEach((tier, index) => {
    if (!tier.name.trim()) problems.push(`Nama variasi ${index + 1} belum diisi.`);
    if (!tier.options.some((o) => o.value.trim())) problems.push(`Variasi ${tier.name || index + 1} belum punya opsi.`);
    const seen = new Set<string>();
    for (const o of tier.options) {
      const key = norm(o.value);
      if (key && seen.has(key)) problems.push(`Opsi "${o.value.trim()}" ditulis dua kali di ${tier.name || `variasi ${index + 1}`}.`);
      seen.add(key);
    }
  });
  if (state.tiers[1] && norm(state.tiers[0].name) === norm(state.tiers[1].name) && state.tiers[0].name.trim()) problems.push("Nama variasi 1 dan 2 tidak boleh sama.");
  const list = combos(state);
  if (list.length > MAX_COMBINATIONS) problems.push(`Maksimal ${MAX_COMBINATIONS} kombinasi; sekarang ${list.length}.`);
  if (list.length && !list.some((combo) => combo.row.enabled)) problems.push("Nyalakan minimal satu varian.");
  return problems;
}

/** Baris yang dikirim: semua yang aktif, plus varian lama yang dimatikan. */
export function payloadCombos(state: VariationState): Combo[] {
  return combos(state).filter((combo) => combo.row.enabled || combo.row.id !== null);
}

/** Bentuk kiriman Laravel untuk ProductGroupRequest. */
export function variationPayload(state: VariationState, showCost: boolean) {
  const [tier1, tier2] = state.tiers;
  return {
    option1_name: tier1.name.trim(),
    option2_name: tier2 ? tier2.name.trim() : "",
    options1: tier1.options
      .filter((o) => o.value.trim())
      .map((o) => ({
        value: o.value.trim(),
        ...(o.original ? { original: o.original } : {}),
        ...(o.image ? { image: o.image } : {}),
        ...(o.removeImage ? { remove_image: 1 } : {}),
      })),
    options2: tier2 ? tier2.options.filter((o) => o.value.trim()).map((o) => ({ value: o.value.trim() })) : [],
    variants: payloadCombos(state).map(({ o1, o2, row, suggestion }) => ({
      ...(row.id ? { id: row.id } : {}),
      option1: o1.value.trim(),
      ...(o2 ? { option2: o2.value.trim() } : {}),
      sku: row.sku.trim() || (row.id ? "" : suggestion),
      barcode: row.barcode,
      location: row.location,
      min_stock: row.min_stock,
      units_per_carton: row.units_per_carton,
      ...Object.fromEntries(MEASURE_FIELDS.map((field) => [field, row[field]])),
      ...(showCost ? { cost: row.cost } : {}),
      enabled: row.enabled ? 1 : 0,
    })),
  };
}

/* ------------------------------------------------------------- tampilan -- */

/** Saran kode dari modul Lokasi Rak untuk isian lokasi (datalist bersama). */
export function LocationCodeList({ codes }: { codes: string[] }) {
  if (!codes.length) return null;
  return (
    <datalist id="location-code-options">
      {codes.map((code) => (
        <option key={code} value={code} />
      ))}
    </datalist>
  );
}

function OptionPhoto({ item, onChange }: { item: OptionItem; onChange: (patch: Partial<OptionItem>) => void }) {
  const [objectUrl, setObjectUrl] = useState<string | null>(null);
  useEffect(() => {
    if (!item.image) {
      setObjectUrl(null);
      return;
    }
    const url = URL.createObjectURL(item.image);
    setObjectUrl(url);
    return () => URL.revokeObjectURL(url);
  }, [item.image]);
  const preview = objectUrl ?? (item.removeImage ? null : item.imageUrl);

  return (
    <div className="group/photo relative shrink-0">
      <label
        className="flex size-10 cursor-pointer items-center justify-center overflow-hidden rounded-lg bg-white text-stone-300 ring-1 ring-line ring-inset hover:ring-stone-400 focus-within:ring-2 focus-within:ring-brand-500"
        title={preview ? "Ganti foto opsi" : "Tambah foto opsi"}
      >
        {preview ? <img src={preview} alt="" className="size-full object-cover" /> : <Icons.camera className="size-4" aria-hidden="true" />}
        <input
          type="file"
          accept="image/jpeg,image/png,image/webp"
          className="sr-only"
          aria-label={`Foto opsi ${item.value || "baru"}`}
          onChange={(e) => {
            const file = e.target.files?.[0] ?? null;
            if (file) onChange({ image: file, removeImage: false });
            e.target.value = "";
          }}
        />
      </label>
      {preview ? (
        <button
          type="button"
          aria-label={`Hapus foto opsi ${item.value}`}
          onClick={() => onChange({ image: null, removeImage: Boolean(item.imageUrl) })}
          className="absolute -top-1.5 -right-1.5 hidden size-4 items-center justify-center rounded-full bg-ink text-white group-hover/photo:flex focus:flex"
        >
          <Icons.close className="size-3" aria-hidden="true" />
        </button>
      ) : null}
    </div>
  );
}

function TierCard({
  index,
  tier,
  withPhotos,
  canRemove,
  errors,
  onChange,
  onRemove,
}: {
  index: number;
  tier: Tier;
  withPhotos: boolean;
  canRemove: boolean;
  errors: (key: string) => string | undefined;
  onChange: (tier: Tier) => void;
  onRemove: () => void;
}) {
  const duplicates = useMemo(() => {
    const counts = new Map<string, number>();
    tier.options.forEach((o) => {
      const key = norm(o.value);
      if (key) counts.set(key, (counts.get(key) ?? 0) + 1);
    });
    return counts;
  }, [tier.options]);

  const setOption = (uidToSet: number, patch: Partial<OptionItem>) => onChange({ ...tier, options: withTrailing(tier.options.map((o) => (o.uid === uidToSet ? { ...o, ...patch } : o))) });
  const removeOption = (uidToRemove: number) => onChange({ ...tier, options: withTrailing(tier.options.filter((o) => o.uid !== uidToRemove)) });

  const paste = (event: ClipboardEvent<HTMLInputElement>, at: OptionItem) => {
    const text = event.clipboardData.getData("text");
    const values = splitValues(text);
    if (values.length < 2) return;
    event.preventDefault();
    const position = tier.options.findIndex((o) => o.uid === at.uid);
    const head = tier.options.slice(0, position);
    const taken = new Set(head.map((o) => norm(o.value)));
    const added = values.filter((v) => !taken.has(norm(v))).map((v) => option(v));
    const first = at.value.trim() === "" ? [] : [at];
    onChange({ ...tier, options: withTrailing([...head, ...first, ...added, ...tier.options.slice(position + 1)]) });
  };

  const filledIndex = (item: OptionItem) => tier.options.filter((o) => o.value.trim()).findIndex((o) => o.uid === item.uid);
  const nameError = errors(`option${index + 1}_name`);

  return (
    <div className="space-y-3 rounded-xl border border-line bg-stone-50/60 p-4">
      <div className="flex items-start gap-3">
        <div className="w-full max-w-xs">
          {" "}
          <label className="mb-1.5 block text-[13px] font-medium text-stone-700" htmlFor={`variation-name-${index}`}>
            Variasi {index + 1}
            <span className="ml-0.5 text-red-500" aria-hidden="true">
              *
            </span>
          </label>
          <Input
            id={`variation-name-${index}`}
            value={tier.name}
            onChange={(e) => onChange({ ...tier, name: e.target.value })}
            placeholder={index === 0 ? "mis. Warna" : "mis. Ukuran"}
            list="variation-name-suggestions"
            aria-invalid={nameError ? true : undefined}
          />
          {nameError ? <p className="mt-1 text-xs font-medium text-red-600">{nameError}</p> : null}
        </div>
        <div className="flex-1" />
        {canRemove ? (
          <Button type="button" variant="ghost" size="icon-sm" onClick={onRemove} aria-label={`Hapus variasi ${index + 1}`} title="Hapus variasi ini" className="text-stone-400 hover:text-red-600">
            <Icons.close />
          </Button>
        ) : null}
      </div>
      <div>
        <p className="mb-1.5 text-[13px] font-medium text-stone-700">
          Opsi
          <span className="ml-1.5 font-normal text-stone-400">Tekan Enter untuk opsi berikutnya, atau tempel daftar &ldquo;S, M, L&rdquo;.</span>
        </p>
        <ul className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
          {tier.options.map((item, position) => {
            const isGhost = position === tier.options.length - 1 && item.value.trim() === "";
            const duplicate = !isGhost && (duplicates.get(norm(item.value)) ?? 0) > 1;
            const serverError = isGhost ? undefined : errors(`options${index + 1}.${filledIndex(item)}.value`);
            return (
              <li key={item.uid} className="flex items-center gap-2">
                {withPhotos ? isGhost ? <span className="size-10 shrink-0" aria-hidden="true" /> : <OptionPhoto item={item} onChange={(patch) => setOption(item.uid, patch)} /> : null}
                <div className="relative min-w-0 flex-1">
                  <Input
                    value={item.value}
                    data-variation-option={`${index}-${position}`}
                    onChange={(e) => setOption(item.uid, { value: e.target.value })}
                    onPaste={(e) => paste(e, item)}
                    onKeyDown={(e) => {
                      if (e.key !== "Enter") return;
                      e.preventDefault();
                      const next = document.querySelector<HTMLInputElement>(`[data-variation-option="${index}-${position + 1}"]`);
                      next?.focus();
                    }}
                    placeholder={isGhost ? "Tambah opsi" : undefined}
                    aria-label={isGhost ? `Tambah opsi ${tier.name || `variasi ${index + 1}`}` : `Opsi ${tier.name || `variasi ${index + 1}`} ${position + 1}`}
                    aria-invalid={duplicate || serverError ? true : undefined}
                    className={cn("pr-9", isGhost && "border-dashed bg-transparent")}
                  />
                  {!isGhost ? (
                    <button
                      type="button"
                      onClick={() => removeOption(item.uid)}
                      aria-label={`Hapus opsi ${item.value}`}
                      className="absolute top-1/2 right-2 -translate-y-1/2 rounded p-1 text-stone-400 hover:bg-stone-100 hover:text-red-600"
                    >
                      <Icons.trash className="size-3.5" aria-hidden="true" />
                    </button>
                  ) : null}
                  {duplicate ? (
                    <p className="mt-1 text-xs font-medium text-red-600">Opsi ini sudah ada.</p>
                  ) : serverError ? (
                    <p className="mt-1 text-xs font-medium text-red-600">{serverError}</p>
                  ) : null}
                </div>
              </li>
            );
          })}
        </ul>
      </div>
    </div>
  );
}

type BulkField = "min_stock" | "units_per_carton" | "location" | "cost" | "weight_grams" | "length_cm" | "width_cm" | "height_cm";
const EMPTY_BULK: Record<BulkField, string> = { min_stock: "", units_per_carton: "", location: "", cost: "", weight_grams: "", length_cm: "", width_cm: "", height_cm: "" };

function BulkBar({ state, showCost, withCodes, onApply }: { state: VariationState; showCost: boolean; withCodes: boolean; onApply: (target: string, values: Partial<Record<BulkField, string>>) => void }) {
  const [target, setTarget] = useState("all");
  const [values, setValues] = useState<Record<BulkField, string>>(EMPTY_BULK);
  const targets = [
    { value: "all", label: "Semua varian" },
    ...state.tiers.flatMap((tier, index) =>
      tier.options.filter((o) => o.value.trim()).map((o) => ({ value: `${index}:${o.uid}`, label: `${tier.name || `Variasi ${index + 1}`}: ${o.value.trim()}` })),
    ),
  ];
  const filled = Object.values(values).some((value) => value.trim() !== "");

  return (
    <div className="rounded-xl border border-line bg-white p-3">
      <p className="mb-2 text-[13px] font-medium text-stone-700">Atur sekaligus</p>
      <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:flex lg:flex-wrap lg:items-center">
        <div className="col-span-2 sm:col-span-3 lg:w-48">
          <Select value={target} onChange={(e) => setTarget(e.target.value)} options={targets} aria-label="Terapkan ke" />
        </div>
        <Input
          className="lg:w-28"
          type="number"
          min={0}
          inputMode="numeric"
          placeholder="Stok min."
          aria-label="Stok minimum sekaligus"
          value={values.min_stock}
          onChange={(e) => setValues((v) => ({ ...v, min_stock: e.target.value }))}
        />
        <Input
          className="lg:w-28"
          type="number"
          min={1}
          inputMode="numeric"
          placeholder="Isi/koli"
          aria-label="Isi per koli sekaligus"
          value={values.units_per_carton}
          onChange={(e) => setValues((v) => ({ ...v, units_per_carton: e.target.value }))}
        />
        <Input
          className="font-mono lg:w-32"
          placeholder="Lokasi rak"
          list={withCodes ? "location-code-options" : undefined}
          aria-label="Lokasi rak sekaligus"
          value={values.location}
          onChange={(e) => setValues((v) => ({ ...v, location: e.target.value }))}
        />
        <Input
          className="lg:w-24"
          type="number"
          min={1}
          inputMode="numeric"
          placeholder="Berat g"
          aria-label="Berat (gram) sekaligus"
          value={values.weight_grams}
          onChange={(e) => setValues((v) => ({ ...v, weight_grams: e.target.value }))}
        />
        {(["length_cm", "width_cm", "height_cm"] as const).map((field) => (
          <Input
            key={field}
            className="lg:w-20"
            type="number"
            min={1}
            inputMode="numeric"
            placeholder={field === "length_cm" ? "P cm" : field === "width_cm" ? "L cm" : "T cm"}
            aria-label={`${field === "length_cm" ? "Panjang" : field === "width_cm" ? "Lebar" : "Tinggi"} (cm) sekaligus`}
            value={values[field]}
            onChange={(e) => setValues((v) => ({ ...v, [field]: e.target.value }))}
          />
        ))}
        {showCost ? (
          <MoneyInput
            className="lg:w-40"
            placeholder="HPP"
            aria-label="HPP sekaligus"
            value={values.cost}
            onValueChange={(cost) => setValues((v) => ({ ...v, cost }))}
          />
        ) : null}
        <Button
          type="button"
          variant="primary"
          disabled={!filled}
          onClick={() => {
            onApply(target, values);
            setValues(EMPTY_BULK);
          }}
        >
          Terapkan
        </Button>
      </div>
    </div>
  );
}

/**
 * Editor variasi lengkap: daftar variasi + opsi, atur sekaligus, dan tabel
 * kombinasi. `errors` memakai kunci galat Laravel (variants.0.sku, dst.).
 */
export function VariationEditor({
  state,
  onChange,
  showCost,
  errors,
  locationCodes = [],
}: {
  state: VariationState;
  onChange: (state: VariationState) => void;
  showCost: boolean;
  errors: ValidationErrors;
  /** Kode dari modul Lokasi Rak; kolom lokasi lalu menyarankan kode itu. */
  locationCodes?: string[];
}) {
  const list = combos(state);
  const sent = payloadCombos(state);
  const orphans = orphanVariants(state);
  const isEdit = state.existing.length > 0;
  const error = (key: string) => errors[key]?.[0];
  const rowError = (combo: Combo, field: string) => {
    const index = sent.findIndex((c) => c.key === combo.key);
    return index >= 0 ? error(`variants.${index}.${field}`) : undefined;
  };

  const setTier = (index: number, tier: Tier) => onChange({ ...state, tiers: state.tiers.map((t, i) => (i === index ? tier : t)) });
  const removeTier = (index: number) => onChange({ ...state, tiers: state.tiers.filter((_, i) => i !== index) });
  const addTier = () => onChange({ ...state, tiers: [...state.tiers, { name: state.tiers[0] && norm(state.tiers[0].name) === "ukuran" ? "Warna" : "Ukuran", options: [option()] }] });
  const setRow = (combo: Combo, patch: Partial<RowValues>) => onChange({ ...state, rows: { ...state.rows, [combo.key]: { ...combo.row, ...patch } } });

  const applyBulk = (target: string, values: Partial<Record<BulkField, string>>) => {
    const [tierIndex, optionUid] = target === "all" ? [null, null] : target.split(":").map(Number);
    const patch = Object.fromEntries(Object.entries(values).filter(([field, value]) => value.trim() !== "" && (field !== "cost" || showCost)));
    const rows = { ...state.rows };
    for (const combo of list) {
      const option = tierIndex === 0 ? combo.o1 : tierIndex === 1 ? combo.o2 : null;
      if (tierIndex !== null && option?.uid !== optionUid) continue;
      rows[combo.key] = { ...combo.row, ...patch };
    }
    onChange({ ...state, rows });
  };

  const fillSkus = () => {
    const rows = { ...state.rows };
    for (const combo of list) if (!combo.row.sku.trim() && combo.suggestion) rows[combo.key] = { ...combo.row, sku: combo.suggestion };
    onChange({ ...state, rows });
  };

  const hasSecond = state.tiers.length > 1;
  const structureChanged = isEdit && state.initialTiers !== state.tiers.length;
  const groups = state.tiers[0].options.filter((o) => o.value.trim()).map((o1) => ({ o1, items: list.filter((combo) => combo.o1.uid === o1.uid) }));
  const activeCount = list.filter((combo) => combo.row.enabled).length;
  const hasMeasures = list.some((combo) => MEASURE_FIELDS.some((field) => combo.row[field] !== ""));
  const [showMeasures, setShowMeasures] = useState(false);
  const measuresOn = showMeasures || hasMeasures;

  return (
    <div className="space-y-4">
      <LocationCodeList codes={locationCodes} />
      <datalist id="variation-name-suggestions">
        {NAME_SUGGESTIONS.map((name) => (
          <option key={name} value={name} />
        ))}
      </datalist>

      {state.tiers.map((tier, index) => (
        <TierCard
          key={index}
          index={index}
          tier={tier}
          withPhotos={index === 0}
          canRemove={state.tiers.length > 1}
          errors={error}
          onChange={(next) => setTier(index, next)}
          onRemove={() => removeTier(index)}
        />
      ))}
      {!hasSecond ? (
        <Button type="button" variant="secondary" size="sm" onClick={addTier}>
          <Icons.plus /> Tambah Variasi 2
        </Button>
      ) : null}
      {structureChanged ? (
        <p role="status" className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-amber-200 ring-inset">
          Jumlah variasi berubah: kombinasi lama tidak cocok lagi, jadi varian lama akan dinonaktifkan (stok dan riwayatnya tetap ada) dan SKU baru dibuat untuk kombinasi baru.
        </p>
      ) : null}

      <div className="space-y-3 border-t border-line pt-4">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <p className="text-sm font-semibold text-ink">Daftar Variasi</p>
            <p className="text-xs text-stone-500">
              {list.length
                ? `${formatNumber(activeCount)} dari ${formatNumber(list.length)} kombinasi aktif. Setiap varian aktif menjadi SKU sendiri dengan stoknya sendiri.`
                : "Isi opsi variasi di atas, tabel kombinasi terbentuk otomatis."}
            </p>
          </div>
          {list.length ? (
            <div className="flex items-end gap-2">
              <div>
                <label htmlFor="variation-sku-prefix" className="mb-1 block text-[11px] font-medium text-stone-500">
                  Awalan SKU
                </label>
                <Input
                  id="variation-sku-prefix"
                  className="h-8 w-28 font-mono text-xs uppercase"
                  placeholder="KAOS"
                  value={state.skuPrefix}
                  onChange={(e) => onChange({ ...state, skuPrefix: e.target.value })}
                />
              </div>
              <Button type="button" variant="secondary" size="sm" onClick={fillSkus} title="Isi SKU yang masih kosong dari awalan dan nama opsi">
                <Icons.sparkles /> Isi SKU kosong
              </Button>
            </div>
          ) : null}
        </div>

        {list.length ? <BulkBar state={state} showCost={showCost} withCodes={locationCodes.length > 0} onApply={applyBulk} /> : null}

        {list.length ? (
          <label className="inline-flex cursor-pointer items-center gap-2 text-xs text-stone-600">
            <input type="checkbox" checked={measuresOn} disabled={hasMeasures} onChange={(e) => setShowMeasures(e.target.checked)} className="size-4 accent-brand-500" />
            Tampilkan kolom berat &amp; ukuran (per satuan dan per koli)
          </label>
        ) : null}

        {list.length ? (
          <div className="-mx-4 overflow-x-auto sm:mx-0 sm:rounded-xl sm:border sm:border-line">
            <table className="w-full min-w-[60rem] text-sm">
              <caption className="sr-only">Daftar variasi</caption>
              <thead className="bg-stone-50/80">
                <tr className="border-b border-line text-left text-xs text-stone-500">
                  <th scope="col" className="sticky left-0 z-10 min-w-32 bg-stone-50 px-3 py-2 font-medium">
                    {state.tiers[0].name || "Variasi 1"}
                  </th>
                  {hasSecond ? (
                    <th scope="col" className="px-2 py-2 font-medium">
                      {state.tiers[1].name || "Variasi 2"}
                    </th>
                  ) : null}
                  <th scope="col" className="px-2 py-2 font-medium">
                    SKU <span className="text-red-500">*</span>
                  </th>
                  <th scope="col" className="px-2 py-2 font-medium">
                    Barcode
                  </th>
                  <th scope="col" className="px-2 py-2 font-medium" title={locationCodes.length ? "Rak utama sebagai keterangan. Saldo per rak diatur lewat Putaway & Pindah Rak." : undefined}>
                    {locationCodes.length ? "Rak Utama" : "Lokasi Rak"}
                  </th>
                  <th scope="col" className="w-24 min-w-24 px-2 py-2 font-medium">
                    Stok Min.
                  </th>
                  <th scope="col" className="w-24 min-w-24 px-2 py-2 font-medium" title="Jumlah satuan dalam satu koli/kardus dari pemasok. Kosongkan bila tidak diterima per koli.">
                    Isi/Koli
                  </th>
                  {measuresOn ? (
                    <>
                      <th scope="col" className="w-24 min-w-24 px-2 py-2 font-medium" title="Berat satu satuan dengan kemasan">
                        Berat (g)
                      </th>
                      <th scope="col" className="min-w-48 px-2 py-2 font-medium" title="Panjang × Lebar × Tinggi satu satuan">
                        P × L × T (cm)
                      </th>
                      <th scope="col" className="w-24 min-w-24 px-2 py-2 font-medium" title="Berat satu koli penuh. Kosong: isi per koli × berat.">
                        Berat Koli (g)
                      </th>
                      <th scope="col" className="min-w-48 px-2 py-2 font-medium" title="Ukuran luar satu koli">
                        Koli P × L × T (cm)
                      </th>
                    </>
                  ) : null}
                  {showCost ? (
                    <th scope="col" className="w-40 min-w-40 px-2 py-2 font-medium">
                      HPP
                    </th>
                  ) : null}
                  {isEdit ? (
                    <th scope="col" className="w-16 px-2 py-2 text-right font-medium">
                      Stok
                    </th>
                  ) : null}
                  <th scope="col" className="w-14 px-2 py-2 text-center font-medium">
                    Aktif
                  </th>
                </tr>
              </thead>
              <tbody>
                {groups.map(({ o1, items }) =>
                  items.map((combo, position) => {
                    const label = [combo.o1.value.trim(), combo.o2?.value.trim()].filter(Boolean).join(" / ");
                    const off = !combo.row.enabled;
                    const field = (name: keyof RowValues, props: Partial<ComponentProps<typeof Input>> = {}) => {
                      const message = rowError(combo, name);
                      return (
                        <td className="px-2 py-1.5 align-top">
                          <Input
                            {...props}
                            value={String(combo.row[name] ?? "")}
                            onChange={(e) => setRow(combo, { [name]: e.target.value } as Partial<RowValues>)}
                            aria-invalid={message ? true : undefined}
                            title={message}
                            className={cn("h-9", props.className)}
                          />
                          {message ? <p className="mt-1 max-w-48 text-[11px] font-medium text-red-600">{message}</p> : null}
                        </td>
                      );
                    };
                    return (
                      <tr key={combo.key} className={cn("border-b border-line last:border-b-0", off && "bg-stone-50/70 [&_input:not([type=checkbox])]:opacity-50")}>
                        {position === 0 ? (
                          <th scope="rowgroup" rowSpan={items.length} className="sticky left-0 z-10 border-r border-line bg-white px-3 py-2 text-left align-top font-medium text-ink">
                            <div className="flex items-center gap-2">
                              <OptionThumb item={o1} />
                              <span className="min-w-0 break-words">{o1.value.trim()}</span>
                            </div>
                            {rowError(combo, "option1") ? <p className="mt-1 text-[11px] font-medium text-red-600">{rowError(combo, "option1")}</p> : null}
                          </th>
                        ) : null}
                        {hasSecond ? <td className="px-2 py-1.5 align-middle text-stone-700">{combo.o2?.value.trim()}</td> : null}
                        {field("sku", {
                          className: "min-w-36 font-mono uppercase",
                          placeholder: combo.row.id ? undefined : combo.suggestion || "SKU",
                          "aria-label": `SKU ${label}`,
                        })}
                        {field("barcode", { className: "min-w-28 font-mono", "aria-label": `Barcode ${label}` })}
                        {field("location", { className: "min-w-24 font-mono", placeholder: "A-01-01", list: locationCodes.length ? "location-code-options" : undefined, "aria-label": `Lokasi rak ${label}` })}
                        {field("min_stock", { type: "number", min: 0, inputMode: "numeric", className: "text-right tabular", "aria-label": `Stok minimum ${label}` })}
                        {field("units_per_carton", { type: "number", min: 1, inputMode: "numeric", className: "text-right tabular", placeholder: "-", "aria-label": `Isi per koli ${label}` })}
                        {measuresOn ? (
                          <>
                            {field("weight_grams", { type: "number", min: 1, inputMode: "numeric", className: "text-right tabular", placeholder: "-", "aria-label": `Berat ${label}` })}
                            <SizeCell combo={combo} prefix="" label={label} setRow={setRow} rowError={rowError} />
                            {field("carton_weight_grams", { type: "number", min: 1, inputMode: "numeric", className: "text-right tabular", placeholder: "-", "aria-label": `Berat koli ${label}` })}
                            <SizeCell combo={combo} prefix="carton_" label={label} setRow={setRow} rowError={rowError} />
                          </>
                        ) : null}
                        {showCost ? (
                          <td className="px-2 py-1.5 align-top">
                            <MoneyInput
                              size="sm"
                              inputClassName="text-right"
                              placeholder="opsional"
                              value={combo.row.cost}
                              onValueChange={(cost) => setRow(combo, { cost })}
                              aria-invalid={rowError(combo, "cost") ? true : undefined}
                              aria-label={`HPP ${label}`}
                            />
                            {rowError(combo, "cost") ? <p className="mt-1 max-w-48 text-[11px] font-medium text-red-600">{rowError(combo, "cost")}</p> : null}
                          </td>
                        ) : null}
                        {isEdit ? (
                          <td className="px-2 py-1.5 text-right align-middle font-medium text-ink tabular-nums">
                            {combo.row.stock === null ? <Badge tone="info">Baru</Badge> : formatNumber(combo.row.stock)}
                          </td>
                        ) : null}
                        <td className="px-2 py-1.5 text-center align-middle">
                          <input
                            type="checkbox"
                            role="switch"
                            checked={combo.row.enabled}
                            onChange={(e) => setRow(combo, { enabled: e.target.checked })}
                            aria-label={`Aktifkan varian ${label}`}
                            className="size-4 cursor-pointer accent-brand-500"
                          />
                        </td>
                      </tr>
                    );
                  }),
                )}
              </tbody>
            </table>
          </div>
        ) : null}
        <p className="text-xs text-stone-500">
          SKU kosong otomatis memakai saran di kolomnya. Matikan kombinasi yang tidak dijual; varian lama yang dimatikan hanya dinonaktifkan, stok dan riwayatnya tetap ada.
        </p>
        {orphans.length ? (
          <div className="rounded-lg border border-line bg-stone-50/60 p-3 text-xs text-stone-600">
            <p className="font-medium text-stone-700">Varian lama di luar daftar opsi ({orphans.length})</p>
            <p className="mt-0.5">Akan disimpan sebagai nonaktif. Tulis lagi opsinya di atas untuk memakai SKU lamanya.</p>
            <ul className="mt-2 flex flex-wrap gap-1.5">
              {orphans.map((variant) => (
                <li key={variant.id}>
                  <Badge tone="neutral">
                    <span className="font-mono">{variant.sku}</span> · {[variant.option1, variant.option2].filter(Boolean).join(" / ")}
                  </Badge>
                </li>
              ))}
            </ul>
          </div>
        ) : null}
      </div>
    </div>
  );
}

/** Tiga isian P × L × T dalam satu sel tabel variasi. */
function SizeCell({ combo, prefix, label, setRow, rowError }: { combo: Combo; prefix: "" | "carton_"; label: string; setRow: (combo: Combo, patch: Partial<RowValues>) => void; rowError: (combo: Combo, field: string) => string | undefined }) {
  const sides = [`${prefix}length_cm`, `${prefix}width_cm`, `${prefix}height_cm`] as const;
  const message = sides.map((side) => rowError(combo, side)).find(Boolean);
  return (
    <td className="px-2 py-1.5 align-top">
      <div className="grid grid-cols-3 gap-1">
        {sides.map((side, i) => (
          <Input
            key={side}
            type="number"
            min={1}
            inputMode="numeric"
            placeholder={["P", "L", "T"][i]}
            value={combo.row[side as keyof RowValues] as string}
            onChange={(e) => setRow(combo, { [side]: e.target.value } as Partial<RowValues>)}
            aria-invalid={rowError(combo, side) ? true : undefined}
            aria-label={`${["Panjang", "Lebar", "Tinggi"][i]}${prefix ? " koli" : ""} ${label}`}
            className="h-9 px-1.5 text-right tabular"
          />
        ))}
      </div>
      {message ? <p className="mt-1 max-w-48 text-[11px] font-medium text-red-600">{message}</p> : null}
    </td>
  );
}

function OptionThumb({ item }: { item: OptionItem }) {
  const [objectUrl, setObjectUrl] = useState<string | null>(null);
  useEffect(() => {
    if (!item.image) {
      setObjectUrl(null);
      return;
    }
    const url = URL.createObjectURL(item.image);
    setObjectUrl(url);
    return () => URL.revokeObjectURL(url);
  }, [item.image]);
  const src = objectUrl ?? (item.removeImage ? null : item.imageUrl);
  if (!src) return null;
  return <img src={src} alt="" className="size-8 shrink-0 rounded-md object-cover ring-1 ring-line" />;
}
