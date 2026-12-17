"use client";

import { forwardRef, useCallback, useLayoutEffect, useRef, type InputHTMLAttributes, type ReactNode } from "react";
import { cn } from "@/lib/utils";
import { controlClass } from "./control";

/**
 * Ubah nilai mentah ("45000", "1250.5", 45000, null) menjadi tampilan
 * Indonesia: 45.000 / 1.250,5. Koma desimal yang baru diketik ("12.")
 * dipertahankan sebagai "12,".
 */
export function formatMoneyInput(raw: string | number | null | undefined, decimals = 0): string {
  if (raw === null || raw === undefined) return "";
  let text = String(raw).trim();
  if (text === "") return "";
  const negative = text.startsWith("-");
  if (negative) text = text.slice(1);
  const [intRaw = "", fracRaw] = text.split(".");
  let intDigits = intRaw.replace(/\D/g, "").replace(/^0+(?=\d)/, "");
  let frac = fracRaw === undefined ? undefined : fracRaw.replace(/\D/g, "");
  if (frac !== undefined && decimals === 0) {
    // Nilai dari server ("45000.00") untuk kolom rupiah bulat.
    if (/[1-9]/.test(frac)) intDigits = String(Math.round(Number(`${intDigits || "0"}.${frac}`)));
    frac = undefined;
  } else if (frac !== undefined && frac.length > decimals) {
    frac = frac.slice(0, decimals);
  }
  const grouped = intDigits.replace(/\B(?=(\d{3})+(?!\d))/g, ".");
  const body = frac === undefined ? grouped : `${grouped || "0"},${frac}`;
  return negative ? `-${body}` : body;
}

/**
 * Kebalikan formatMoneyInput: teks ketikan ("Rp 45.000", "1.250,5") menjadi
 * nilai mentah untuk dikirim ke server ("45000", "1250.5"). Kosong = "".
 */
export function parseMoneyInput(text: string, decimals = 0, allowNegative = false): string {
  const negative = allowNegative && /^\s*(Rp\s*)?-/i.test(text);
  const cleaned = text.replace(/[^\d,]/g, "");
  const comma = cleaned.indexOf(",");
  let intPart = comma >= 0 ? cleaned.slice(0, comma) : cleaned;
  const frac = comma >= 0 && decimals > 0 ? cleaned.slice(comma + 1).replace(/,/g, "").slice(0, decimals) : undefined;
  if (comma >= 0 && decimals === 0) intPart = cleaned.replace(/,/g, "");
  intPart = intPart.replace(/^0+(?=\d)/, "");
  if (intPart === "" && frac === undefined) return negative ? "-" : "";
  if (intPart === "") intPart = "0";
  const raw = frac === undefined ? intPart : `${intPart}.${frac}`;
  return negative ? `-${raw}` : raw;
}

/** Banyaknya karakter angka/koma di kanan posisi kursor; dipakai memulihkan kursor setelah format ulang. */
function significantAfter(text: string, caret: number) {
  return text.slice(caret).replace(/[^\d,]/g, "").length;
}

function caretFor(text: string, after: number) {
  if (after <= 0) return text.length;
  let seen = 0;
  for (let i = text.length - 1; i >= 0; i--) {
    if (/[\d,]/.test(text[i])) seen++;
    if (seen === after) return i;
  }
  return 0;
}

export type MoneyInputProps = Omit<InputHTMLAttributes<HTMLInputElement>, "value" | "defaultValue" | "onChange" | "type" | "prefix" | "size"> & {
  value: string | number | null | undefined;
  /** Menerima nilai mentah (tanpa titik ribuan, desimal pakai titik). */
  onValueChange: (raw: string) => void;
  /** Jumlah digit desimal yang boleh diketik (bawaan 0 = rupiah bulat). */
  decimals?: number;
  allowNegative?: boolean;
  /** Awalan di dalam kotak; bawaan "Rp", false untuk tanpa awalan. */
  prefix?: ReactNode | false;
  size?: "sm" | "md";
  /** Kelas untuk pembungkus (lebar, margin). */
  className?: string;
  /** Kelas untuk elemen input (perataan teks, dll). */
  inputClassName?: string;
};

/**
 * Kolom isian nominal uang: tampil "Rp 45.000" saat diketik, tetapi
 * `onValueChange` selalu menerima angka mentah ("45000") sehingga form dan
 * server tidak berubah. Dipakai untuk semua isian harga/HPP/gaji/tagihan.
 */
export const MoneyInput = forwardRef<HTMLInputElement, MoneyInputProps>(function MoneyInput(
  { value, onValueChange, decimals = 0, allowNegative = false, prefix = "Rp", size = "md", className, inputClassName, placeholder, ...props },
  forwardedRef,
) {
  const innerRef = useRef<HTMLInputElement | null>(null);
  const pendingCaret = useRef<number | null>(null);
  const display = formatMoneyInput(value, decimals);

  const setRef = useCallback(
    (el: HTMLInputElement | null) => {
      innerRef.current = el;
      if (typeof forwardedRef === "function") forwardedRef(el);
      else if (forwardedRef) forwardedRef.current = el;
    },
    [forwardedRef],
  );

  useLayoutEffect(() => {
    const el = innerRef.current;
    if (pendingCaret.current === null || !el || document.activeElement !== el) return;
    const pos = caretFor(el.value, pendingCaret.current);
    pendingCaret.current = null;
    el.setSelectionRange(pos, pos);
  });

  return (
    <div className={cn("relative", className)}>
      {prefix !== false ? (
        <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-stone-400">
          {prefix}
        </span>
      ) : null}
      <input
        ref={setRef}
        type="text"
        inputMode={decimals > 0 ? "decimal" : "numeric"}
        autoComplete="off"
        value={display}
        placeholder={placeholder ?? "0"}
        onChange={(e) => {
          const el = e.target;
          pendingCaret.current = significantAfter(el.value, el.selectionStart ?? el.value.length);
          onValueChange(parseMoneyInput(el.value, decimals, allowNegative));
        }}
        onKeyDown={(e) => {
          if (e.key !== "ArrowUp" && e.key !== "ArrowDown") return;
          // Naik/turun seribu (atau 1 bila nilainya kecil), meniru kolom angka biasa.
          const current = Number(String(value ?? "").replace(/^-$/, "")) || 0;
          const step = Math.abs(current) >= 10000 ? 1000 : 1;
          const next = current + (e.key === "ArrowUp" ? step : -step);
          if (next < 0 && !allowNegative) return;
          e.preventDefault();
          onValueChange(String(next));
        }}
        className={cn(controlClass, "tabular", size === "sm" ? "h-9" : "h-10", prefix !== false && "pl-9", inputClassName)}
        {...props}
      />
    </div>
  );
});
