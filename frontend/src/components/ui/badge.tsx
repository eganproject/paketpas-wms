import { cva, type VariantProps } from "class-variance-authority";
import type { HTMLAttributes } from "react";
import { cn } from "@/lib/utils";

export const badgeVariants = cva("inline-flex items-center gap-1 whitespace-nowrap rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset", {
  variants: {
    tone: {
      neutral: "bg-stone-100 text-stone-700 ring-stone-200",
      success: "bg-emerald-50 text-emerald-700 ring-emerald-200",
      warning: "bg-amber-50 text-amber-800 ring-amber-200",
      danger: "bg-red-50 text-red-700 ring-red-200",
      info: "bg-sky-50 text-sky-700 ring-sky-200",
      brand: "bg-brand-100 text-brand-700 ring-brand-200",
      dark: "bg-ink text-white ring-ink",
      purple: "bg-violet-50 text-violet-700 ring-violet-200",
    },
  },
  defaultVariants: { tone: "neutral" },
});

export type BadgeTone = NonNullable<VariantProps<typeof badgeVariants>["tone"]>;

export function Badge({ className, tone, dot, ...props }: HTMLAttributes<HTMLSpanElement> & VariantProps<typeof badgeVariants> & { dot?: boolean }) {
  return (
    <span className={cn(badgeVariants({ tone }), className)} {...props}>
      {dot ? <span className="size-1.5 rounded-full bg-current" aria-hidden="true" /> : null}
      {props.children}
    </span>
  );
}

/** Warna badge dari kata status yang umum dipakai di aplikasi. */
export function toneForStatus(status: string | null | undefined): BadgeTone {
  const s = (status ?? "").toLowerCase();
  if (/(posted|selesai|done|completed|paid|lunas|active|aktif|approved|disetujui|terkirim|shipped|delivered|hadir|ok|success|berhasil|synced)/.test(s)) return "success";
  if (/(draft|pending|menunggu|waiting|trial|process|proses|open|baru|new|queued)/.test(s)) return "warning";
  if (/(cancel|batal|rejected|ditolak|failed|gagal|void|suspended|ditangguhkan|expired|overdue|past_due|error|alpha|absen)/.test(s)) return "danger";
  return "neutral";
}
