"use client";

import { ProductPicker } from "@/components/inbounds/product-picker";

/** Pilihan bahan/barang yang bisa dicari (memakai ProductPicker). */
export function ItemPicker({
  items,
  value,
  onChange,
  placeholder,
  invalid,
  label,
  id,
}: {
  items: Array<{ id: number; code?: string; sku?: string; name: string; unit?: string | null }>;
  value: string;
  onChange: (id: string) => void;
  placeholder?: string;
  invalid?: boolean;
  label?: string;
  id?: string;
}) {
  return (
    <ProductPicker
      id={id}
      label={label}
      invalid={invalid}
      placeholder={placeholder}
      value={value}
      onChange={onChange}
      options={items.map((item) => ({ id: item.id, sku: item.code ?? item.sku ?? "", name: item.unit ? `${item.name} (${item.unit})` : item.name }))}
    />
  );
}
