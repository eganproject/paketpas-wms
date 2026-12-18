"use client";

import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Modal } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Select } from "@/components/ui/select";
import { buildUrl, type Query } from "@/lib/api";
import { cn } from "@/lib/utils";

type Layout = { key: string; label: string; hint?: string };

const FALLBACK: Layout[] = [
  { key: "thermal-100x75", label: "Thermal 100 × 75 mm" },
  { key: "thermal-100x50", label: "Thermal 100 × 50 mm" },
  { key: "a4-8", label: "A4 – 8 label (2 × 4)" },
  { key: "thermal-50x30", label: "Thermal 50 × 30 mm" },
  { key: "thermal-75x50", label: "Thermal 75 × 50 mm" },
  { key: "a4-14", label: "A4 – 14 label (2 × 7)" },
  { key: "a4-21", label: "A4 – 21 label (3 × 7)" },
];

const LAYOUT_KEY = "location-label-layout";
const CODE_KEY = "location-label-code";

function read(key: string): string | null {
  try {
    return typeof window === "undefined" ? null : window.localStorage.getItem(key);
  } catch {
    return null;
  }
}

function write(key: string, value: string) {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    // Penyimpanan diblokir: pilihan hanya berlaku untuk sekali cetak ini.
  }
}

/**
 * Cetak label lokasi rak (PDF di tab baru): pilih ukuran dan jenis kode (QR
 * atau barcode garis Code 128). `query`: { ids } atau saringan daftar + scope=filtered.
 */
export function LocationLabelMenu({ query, layouts, label = "Cetak Label", disabled }: { query: Query; layouts?: Layout[]; label?: string; disabled?: boolean }) {
  const options = layouts?.length ? layouts : FALLBACK;
  const [open, setOpen] = useState(false);
  const [layout, setLayout] = useState(() => {
    const saved = read(LAYOUT_KEY);
    return saved && options.some((o) => o.key === saved) ? saved : options[0].key;
  });
  const [code, setCode] = useState<"qr" | "barcode">(() => (read(CODE_KEY) === "barcode" ? "barcode" : "qr"));
  // Daftar ukuran dari server datang setelah render pertama: pilihan yang
  // tidak ada di daftar jatuh ke ukuran pertama.
  const chosen = options.some((o) => o.key === layout) ? layout : options[0].key;
  const hint = options.find((o) => o.key === chosen)?.hint;

  const print = () => {
    write(LAYOUT_KEY, chosen);
    write(CODE_KEY, code);
    window.open(buildUrl("/admin/locations/labels/pdf", { ...query, layout: chosen, code }), "_blank", "noopener");
    setOpen(false);
  };

  return (
    <>
      <Button variant="secondary" disabled={disabled} onClick={() => setOpen(true)}>
        <Icons.printer /> {label}
      </Button>
      <Modal
        open={open}
        onOpenChange={setOpen}
        title="Cetak label lokasi"
        size="sm"
        footer={
          <>
            <Button variant="secondary" onClick={() => setOpen(false)}>
              Batal
            </Button>
            <Button variant="primary" onClick={print}>
              <Icons.printer /> Buka PDF
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <fieldset>
            <legend className="text-sm text-ink">Jenis kode</legend>
            <div className="mt-2 grid grid-cols-2 gap-2">
              {(
                [
                  { value: "qr", title: "QR code", hint: "Kamera HP & scanner 2D" },
                  { value: "barcode", title: "Barcode garis", hint: "Scanner laser (Code 128)" },
                ] as const
              ).map((option) => (
                <label
                  key={option.value}
                  className={cn(
                    "flex cursor-pointer flex-col gap-1 rounded-lg border p-3 transition focus-within:ring-2 focus-within:ring-brand-500",
                    code === option.value ? "border-ink bg-stone-50/60" : "border-line hover:border-stone-300",
                  )}
                >
                  <input type="radio" name="location_code" value={option.value} checked={code === option.value} onChange={() => setCode(option.value)} className="sr-only" />
                  <span className="flex items-center gap-1.5 text-sm font-medium text-ink">
                    {option.value === "qr" ? <Icons.qr /> : <Icons.barcode />} {option.title}
                  </span>
                  <span className="text-[11px] leading-tight text-stone-500">{option.hint}</span>
                </label>
              ))}
            </div>
          </fieldset>
          <Field label="Ukuran label" hint={hint}>
            <Select value={chosen} onChange={(e) => setLayout(e.target.value)} options={options.map((o) => ({ value: o.key, label: o.label }))} />
          </Field>
        </div>
      </Modal>
    </>
  );
}
