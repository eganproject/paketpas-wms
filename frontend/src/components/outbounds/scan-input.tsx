"use client";

import { forwardRef, type FormEvent, type ReactNode } from "react";
import { Icons } from "@/components/icons";
import { cn } from "@/lib/utils";

/**
 * Kolom scan besar: scanner genggam mengetik kode lalu menekan Enter,
 * jadi formulir dikirim lewat Enter dan kolomnya langsung kosong lagi.
 */
export const ScanInput = forwardRef<
  HTMLInputElement,
  {
    value: string;
    onChange: (value: string) => void;
    onSubmit: () => void;
    placeholder: string;
    label: string;
    busy?: boolean;
    disabled?: boolean;
    buttonLabel?: string;
    before?: ReactNode;
    className?: string;
  }
>(function ScanInput({ value, onChange, onSubmit, placeholder, label, busy, disabled, buttonLabel = "Proses", before, className }, ref) {
  const submit = (event: FormEvent) => {
    event.preventDefault();
    onSubmit();
  };

  return (
    <div className={cn("flex items-stretch gap-2", className)}>
      {before}
      <form onSubmit={submit} className="min-w-0 flex-1" role="search" aria-label="Kolom scan">
        <div className="relative">
          <span className="pointer-events-none absolute inset-y-0 left-0 flex w-12 items-center justify-center text-stone-500">
            <Icons.search className="size-5" aria-hidden="true" />
          </span>
          <input
            ref={ref}
            value={value}
            onChange={(event) => onChange(event.target.value)}
            type="text"
            inputMode="text"
            autoComplete="off"
            autoCapitalize="off"
            autoCorrect="off"
            spellCheck={false}
            enterKeyHint="go"
            disabled={disabled}
            aria-label={label}
            placeholder={placeholder}
            className="block h-14 w-full rounded-lg border border-line bg-white pl-12 pr-28 font-mono text-lg text-ink placeholder:font-sans placeholder:text-sm placeholder:text-stone-400 focus:border-stone-400 focus:outline-none focus:ring-2 focus:ring-stone-900/10 disabled:opacity-60"
          />
          <div className="absolute inset-y-0 right-0 flex items-center pr-2">
            <button
              type="submit"
              disabled={!value.trim() || disabled}
              className="inline-flex h-10 items-center justify-center rounded-md bg-stone-900 px-4 text-sm font-medium text-white transition hover:bg-stone-800 disabled:opacity-40"
            >
              {busy ? <Icons.spinner className="size-4 animate-spin" aria-label="Memproses" /> : buttonLabel}
            </button>
          </div>
        </div>
      </form>
    </div>
  );
});

export interface HistoryEntry {
  id: number;
  type: "success" | "error";
  message: string;
  code: string;
  at: string;
}

export function ScanFeedback({ feedback }: { feedback: { type: "success" | "error"; message: string } | null }) {
  return (
    <div aria-live="assertive" role="status">
      {feedback ? (
        <div className={cn("mt-4 flex items-start gap-3 rounded-lg p-3.5", feedback.type === "success" ? "bg-emerald-50" : "bg-rose-50")}>
          {feedback.type === "success" ? (
            <Icons.circleCheck className="mt-0.5 size-4 shrink-0 text-emerald-700" aria-hidden="true" />
          ) : (
            <Icons.circleX className="mt-0.5 size-4 shrink-0 text-rose-600" aria-hidden="true" />
          )}
          <p className={cn("text-sm", feedback.type === "success" ? "text-emerald-800" : "text-rose-700")}>{feedback.message}</p>
        </div>
      ) : null}
    </div>
  );
}

export function ScanHistory({ entries, title = "Scan Terakhir" }: { entries: HistoryEntry[]; title?: string }) {
  if (!entries.length) return null;
  return (
    <section className="overflow-hidden rounded-xl border border-line bg-white" aria-label={title}>
      <div className="border-b border-line px-4 py-2.5">
        <h2 className="text-sm font-semibold text-ink">{title}</h2>
      </div>
      <ul className="divide-y divide-line">
        {entries.map((entry) => (
          <li key={entry.id} className="flex items-center gap-3 px-4 py-2.5">
            <span
              className={cn(
                "inline-flex size-6 shrink-0 items-center justify-center rounded-full",
                entry.type === "success" ? "bg-emerald-100 text-emerald-700" : "bg-rose-100 text-rose-700",
              )}
            >
              {entry.type === "success" ? <Icons.check className="size-3" aria-label="Berhasil" /> : <Icons.close className="size-3" aria-label="Gagal" />}
            </span>
            <div className="min-w-0 flex-1">
              <p className="truncate text-xs text-stone-700">{entry.message}</p>
              <p className="truncate font-mono text-[11px] text-stone-400">{entry.code}</p>
            </div>
            <span className="shrink-0 font-mono text-[11px] text-stone-400">{entry.at}</span>
          </li>
        ))}
      </ul>
    </section>
  );
}

export function ProgressBar({ value, done, label }: { value: number; done?: boolean; label: string }) {
  const pct = Math.max(0, Math.min(100, Math.round(value)));
  return (
    <div
      className={cn("h-2 w-full overflow-hidden rounded-full", done ? "bg-emerald-200" : "bg-stone-100")}
      role="progressbar"
      aria-label={label}
      aria-valuemin={0}
      aria-valuemax={100}
      aria-valuenow={pct}
    >
      <div className={cn("h-full rounded-full transition-all duration-300", done ? "bg-emerald-600" : "bg-blue-500")} style={{ width: `${pct}%` }} />
    </div>
  );
}
