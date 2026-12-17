"use client";

import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { DropdownMenu } from "@/components/ui/dropdown";
import { buildUrl, type Query } from "@/lib/api";

const FALLBACK = [
  { key: "thermal-100x75", label: "Thermal 100 × 75 mm" },
  { key: "thermal-100x50", label: "Thermal 100 × 50 mm" },
  { key: "a4-8", label: "A4 – 8 label (2 × 4)" },
];

/** Cetak label QR lokasi (PDF di tab baru). `query`: { ids } atau saringan daftar + scope=filtered. */
export function LocationLabelMenu({ query, layouts, label = "Cetak Label", disabled }: { query: Query; layouts?: Array<{ key: string; label: string }>; label?: string; disabled?: boolean }) {
  return (
    <DropdownMenu
      align="end"
      trigger={
        <Button variant="secondary" disabled={disabled}>
          <Icons.printer /> {label}
        </Button>
      }
      items={(layouts?.length ? layouts : FALLBACK).map((layout) => ({
        label: layout.label,
        icon: <Icons.qr />,
        onSelect: () => window.open(buildUrl("/admin/locations/labels/pdf", { ...query, layout: layout.key }), "_blank", "noopener"),
      }))}
    />
  );
}
