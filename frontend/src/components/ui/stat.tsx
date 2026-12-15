import type { ReactNode } from "react";
import Link from "next/link";
import { cn } from "@/lib/utils";

/** Kartu angka ringkasan. */
export function StatCard({
  label,
  value,
  hint,
  tone = "neutral",
  href,
  icon,
}: {
  label: ReactNode;
  value: ReactNode;
  hint?: ReactNode;
  tone?: "neutral" | "danger" | "warning" | "success" | "brand";
  href?: string;
  icon?: ReactNode;
}) {
  const body = (
    <>
      <div className="flex items-center justify-between gap-2">
        <p className="text-[13px] text-stone-500">{label}</p>
        {icon ? <span className="text-stone-400 [&_svg]:size-4">{icon}</span> : null}
      </div>
      <p
        className={cn(
          "mt-1.5 text-2xl font-semibold tracking-tight tabular",
          { neutral: "text-ink", danger: "text-red-600", warning: "text-amber-600", success: "text-emerald-600", brand: "text-brand-600" }[tone],
        )}
      >
        {value}
      </p>
      {hint ? <p className="mt-1 text-xs text-stone-500">{hint}</p> : null}
    </>
  );
  const cls = "block rounded-[var(--radius-card)] border border-line bg-white px-4 py-3.5";
  return href ? (
    <Link href={href} className={cn(cls, "transition-colors hover:border-stone-300 hover:bg-stone-50/60")}>
      {body}
    </Link>
  ) : (
    <div className={cls}>{body}</div>
  );
}

export function StatGrid({ children, className }: { children: ReactNode; className?: string }) {
  return <div className={cn("grid grid-cols-2 gap-3 lg:grid-cols-4", className)}>{children}</div>;
}
