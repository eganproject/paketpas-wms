"use client";

import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { DropdownMenu } from "@/components/ui/dropdown";
import { buildUrl, type Query } from "@/lib/api";

/** Ukuran label koli (App\Support\CartonLabelLayout). */
export const CARTON_LABEL_LAYOUTS = [
  { key: "thermal-100x75", label: "Thermal 100 × 75 mm" },
  { key: "thermal-100x50", label: "Thermal 100 × 50 mm" },
  { key: "a4-8", label: "A4 – 8 label (2 × 4)" },
] as const;

/**
 * Tombol cetak label QR koli. PDF dibuka di tab baru supaya langsung bisa
 * dicetak. `query` memilih kolinya: { inbound }, { ids }, atau saringan
 * daftar Koli dengan scope=filtered.
 */
export function CartonLabelMenu({ query, label = "Cetak Label Koli", variant = "secondary", size }: { query: Query; label?: string; variant?: "primary" | "secondary"; size?: "sm" }) {
  return (
    <DropdownMenu
      align="end"
      trigger={
        <Button variant={variant} size={size}>
          <Icons.printer /> {label}
        </Button>
      }
      items={CARTON_LABEL_LAYOUTS.map((layout) => ({
        label: layout.label,
        icon: <Icons.qr />,
        onSelect: () => window.open(buildUrl("/admin/cartons/labels/pdf", { ...query, layout: layout.key }), "_blank", "noopener"),
      }))}
    />
  );
}
