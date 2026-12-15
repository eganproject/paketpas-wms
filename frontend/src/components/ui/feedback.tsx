import type { ReactNode } from "react";
import { Icons, type LucideIcon } from "@/components/icons";
import { cn } from "@/lib/utils";

export function Skeleton({ className }: { className?: string }) {
  return <div className={cn("animate-pulse rounded-md bg-stone-200/70", className)} aria-hidden="true" />;
}

export function PageSkeleton() {
  return (
    <div className="space-y-6" aria-busy="true" aria-label="Memuat halaman">
      <div className="space-y-2">
        <Skeleton className="h-7 w-56" />
        <Skeleton className="h-4 w-80 max-w-full" />
      </div>
      <div className="flex gap-2">
        <Skeleton className="h-9 w-28" />
        <Skeleton className="h-9 w-28" />
        <Skeleton className="h-9 w-28" />
      </div>
      <div className="space-y-2">
        {Array.from({ length: 8 }).map((_, i) => (
          <Skeleton key={i} className="h-14 w-full" />
        ))}
      </div>
    </div>
  );
}

export function EmptyState({
  icon: Icon = Icons.package,
  title,
  description,
  action,
  className,
}: {
  icon?: LucideIcon;
  title: ReactNode;
  description?: ReactNode;
  action?: ReactNode;
  className?: string;
}) {
  return (
    <div className={cn("flex flex-col items-center justify-center px-6 py-14 text-center", className)}>
      <div className="mb-3 flex size-12 items-center justify-center rounded-2xl bg-stone-100 text-stone-500">
        <Icon className="size-6" aria-hidden="true" />
      </div>
      <p className="text-sm font-semibold text-ink">{title}</p>
      {description ? <p className="mt-1 max-w-sm text-[13px] text-stone-500">{description}</p> : null}
      {action ? <div className="mt-4">{action}</div> : null}
    </div>
  );
}

export function Alert({
  tone = "info",
  title,
  children,
  action,
  className,
}: {
  tone?: "info" | "success" | "warning" | "danger";
  title?: ReactNode;
  children?: ReactNode;
  action?: ReactNode;
  className?: string;
}) {
  const styles = {
    info: ["border-sky-200 bg-sky-50 text-sky-900", Icons.info],
    success: ["border-emerald-200 bg-emerald-50 text-emerald-900", Icons.success],
    warning: ["border-amber-200 bg-amber-50 text-amber-900", Icons.alert],
    danger: ["border-red-200 bg-red-50 text-red-800", Icons.warning],
  } as const;
  const [cls, Icon] = styles[tone];
  return (
    <div role={tone === "danger" ? "alert" : "status"} className={cn("flex items-start gap-3 rounded-xl border px-4 py-3 text-sm", cls, className)}>
      <Icon className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
      <div className="min-w-0 flex-1">
        {title ? <p className="font-semibold">{title}</p> : null}
        {children ? <div className={cn(title && "mt-0.5")}>{children}</div> : null}
      </div>
      {action ? <div className="shrink-0">{action}</div> : null}
    </div>
  );
}

export function ErrorState({ error, onRetry }: { error: unknown; onRetry?: () => void }) {
  const message = error instanceof Error ? error.message : "Halaman gagal dimuat.";
  const status = (error as { status?: number })?.status;
  return (
    <EmptyState
      icon={status === 403 ? Icons.lock : Icons.alert}
      title={status === 403 ? "Tidak ada akses" : status === 404 ? "Tidak ditemukan" : "Halaman gagal dimuat"}
      description={message}
      action={
        onRetry && status !== 403 && status !== 404 ? (
          <button type="button" onClick={onRetry} className="text-sm font-medium text-ink underline underline-offset-4">
            Coba lagi
          </button>
        ) : null
      }
    />
  );
}
