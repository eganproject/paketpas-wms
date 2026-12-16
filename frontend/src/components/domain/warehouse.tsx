"use client";

import type { ReactNode } from "react";
import { Field } from "@/components/ui/field";
import { Select } from "@/components/ui/input";

/** Gudang aktif dari Warehouse::options() di Laravel. */
export interface WarehouseOption {
  id: number;
  code: string;
  name: string;
  is_default: boolean;
}

/** Relasi `warehouse` yang dimuat pada dokumen (bisa tidak ada). */
export interface WarehouseRef {
  id: number;
  name: string;
}

/** Pilihan gudang hanya tampil bila tenant punya lebih dari satu gudang aktif. */
export function hasManyWarehouses(warehouses: WarehouseOption[] | undefined | null): boolean {
  return (warehouses?.length ?? 0) > 1;
}

export function defaultWarehouseId(warehouses: WarehouseOption[] | undefined | null): string {
  const found = warehouses?.find((w) => w.is_default) ?? warehouses?.[0];
  return found ? String(found.id) : "";
}

export function warehouseOptions(warehouses: WarehouseOption[] | undefined | null) {
  return (warehouses ?? []).map((w) => ({ value: String(w.id), label: w.is_default ? `${w.name} (default)` : w.name }));
}

/**
 * Field "Gudang" di form dokumen. Tidak dirender bila hanya ada satu gudang
 * (dokumen otomatis memakai gudang default).
 */
export function WarehouseField({
  warehouses,
  value,
  onChange,
  error,
  label = "Gudang",
  hint,
  className,
  disabled,
}: {
  warehouses: WarehouseOption[] | undefined | null;
  value: string;
  onChange: (value: string) => void;
  error?: string | null;
  label?: string;
  hint?: ReactNode;
  className?: string;
  disabled?: boolean;
}) {
  if (!hasManyWarehouses(warehouses)) return null;

  return (
    <Field label={label} required error={error ?? undefined} hint={hint} className={className}>
      <Select value={value} onChange={(e) => onChange(e.target.value)} options={warehouseOptions(warehouses)} disabled={disabled} aria-label={label} />
    </Field>
  );
}

/** Saringan gudang di bilah alat daftar. Tidak dirender bila hanya satu gudang. */
export function WarehouseFilter({
  warehouses,
  value,
  onChange,
  className = "sm:w-48",
}: {
  warehouses: WarehouseOption[] | undefined | null;
  value: string;
  onChange: (value: string) => void;
  className?: string;
}) {
  if (!hasManyWarehouses(warehouses)) return null;

  return (
    <Select aria-label="Gudang" value={value} onChange={(e) => onChange(e.target.value)} placeholder="Semua gudang" options={warehouseOptions(warehouses)} className={className} />
  );
}

/** Saringan gudang untuk FilterBar; tersembunyi bila hanya satu gudang. */
export function warehouseFilterDef(warehouses: WarehouseOption[] | undefined | null, { primary = true, key = "warehouse" }: { primary?: boolean; key?: string } = {}) {
  return { kind: "select" as const, key, label: "Gudang", options: warehouseOptions(warehouses), primary, hidden: !hasManyWarehouses(warehouses) };
}
