import type { ReactNode } from "react";
import { cn } from "@/lib/utils";

/** Judul halaman + ringkasan satu baris + tombol aksi (gaya nomor 5). */
export function PageHeader({ title, summary, actions, className, back }: { title: ReactNode; summary?: ReactNode; actions?: ReactNode; className?: string; back?: ReactNode }) {
  return (
    <header className={cn("flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between", className)}>
      <div className="min-w-0">
        {back ? <div className="mb-2">{back}</div> : null}
        <h1 className="text-2xl font-semibold tracking-tight text-ink sm:text-[28px]">{title}</h1>
        {summary ? <p className="mt-1 text-sm text-stone-500">{summary}</p> : null}
      </div>
      {actions ? <div className="flex flex-wrap items-center gap-2">{actions}</div> : null}
    </header>
  );
}

/** Satu bagian berjudul di dalam halaman/sheet. */
export function Section({ title, aside, children, className }: { title: ReactNode; aside?: ReactNode; children: ReactNode; className?: string }) {
  return (
    <section className={cn("space-y-3", className)}>
      <div className="flex items-baseline justify-between gap-3">
        <h3 className="text-[15px] font-semibold text-ink">{title}</h3>
        {aside ? <div className="text-[13px] text-stone-500">{aside}</div> : null}
      </div>
      {children}
    </section>
  );
}
