"use client";

/**
 * Komponen bersama modul Bahan Baku, Pembelian, Produksi, dan Akuntansi.
 * Semua aturan bisnis tetap di Laravel; di sini hanya tampilan dan form.
 */
import Link from "next/link";
import { useRouter } from "next/navigation";
import type { ReactNode } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/products/back-link";
import { Badge, type BadgeTone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { Paginated, ValidationErrors } from "@/lib/types";
import { cn } from "@/lib/utils";

export interface OptionRow {
  value: string;
  label: string;
}

const qtyFormat = new Intl.NumberFormat("id-ID", { maximumFractionDigits: 3 });

/** Jumlah desimal (12,5 m) dengan satuan. */
export function formatQty(value: unknown, unit?: string | null): string {
  const n = typeof value === "number" ? value : Number(value ?? 0);
  const text = Number.isFinite(n) ? qtyFormat.format(n) : "0";
  return unit ? `${text} ${unit}` : text;
}

export function num(value: unknown): number {
  const n = typeof value === "number" ? value : Number(value ?? 0);
  return Number.isFinite(n) ? n : 0;
}

const STATUS_TONES: Record<string, BadgeTone> = {
  draft: "neutral",
  ordered: "info",
  partial: "warning",
  received: "success",
  closed: "dark",
  cancelled: "danger",
  unpaid: "warning",
  paid: "success",
  in_progress: "info",
  completed: "success",
};

export function StatusBadge({ status, label }: { status: string; label?: string | null }) {
  return (
    <Badge tone={STATUS_TONES[status] ?? "neutral"} dot>
      {label ?? status}
    </Badge>
  );
}

export function rowError(errors: ValidationErrors, key: string): string | undefined {
  return errors[key]?.[0];
}

/** Input angka desimal yang tetap menerima koma dari keyboard Indonesia. */
export function NumberInput({
  value,
  onChange,
  step = "any",
  min = 0,
  className,
  ...props
}: {
  value: number | string;
  onChange: (value: string) => void;
  step?: string;
  min?: number;
  className?: string;
  placeholder?: string;
  "aria-label"?: string;
  disabled?: boolean;
  id?: string;
  "aria-invalid"?: boolean;
}) {
  return (
    <Input
      type="number"
      inputMode="decimal"
      step={step}
      min={min}
      value={value}
      onChange={(e) => onChange(e.target.value.replace(",", "."))}
      className={cn("tabular text-right", className)}
      {...props}
    />
  );
}

/** Kerangka halaman daftar: judul, ringkasan, saringan, tabel, halaman. */
export function ListPage<T extends { id: number }, D>({
  title,
  summary,
  path,
  rows: pickRows,
  columns,
  createHref,
  createAbility,
  createLabel,
  chips,
  chipKey = "status",
  stats,
  searchPlaceholder = "Cari…",
  detailHref,
  emptyTitle,
  emptyDescription,
  extraFilters,
  headerActions,
}: {
  title: string;
  summary: ReactNode;
  path: string;
  rows: (data: D) => Paginated<T>;
  columns: Column<T>[];
  createHref?: string;
  createAbility?: string;
  createLabel?: string;
  chips?: OptionRow[];
  chipKey?: string;
  stats?: (data: D) => ReactNode;
  searchPlaceholder?: string;
  detailHref?: (row: T) => string;
  emptyTitle: string;
  emptyDescription: string;
  extraFilters?: (state: ReturnType<typeof useQueryState>, data: D | undefined) => ReactNode;
  headerActions?: ReactNode;
}) {
  const router = useRouter();
  const state = useQueryState();
  const { query, get, update } = state;
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<D>(path, query);
  const page = data ? pickRows(data) : undefined;
  const filtered = Object.keys(query).some((key) => !["page", "per_page", "sort", "dir"].includes(key));

  const createButton =
    createHref && createAbility && can(createAbility) ? (
      <Button asChild variant="primary">
        <Link href={createHref}>
          <Icons.plus /> {createLabel}
        </Link>
      </Button>
    ) : null;

  return (
    <div className="space-y-5">
      <PageHeader
        title={title}
        summary={summary}
        actions={
          <>
            {headerActions}
            {createButton}
          </>
        }
      />
      {data && stats ? stats(data) : null}
      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          {chips ? <FilterChips label="Status" value={get(chipKey)} onChange={(value) => update({ [chipKey]: value })} chips={[{ value: "", label: "Semua" }, ...chips]} /> : null}
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder={searchPlaceholder} className="min-w-0 flex-1" />
            {extraFilters ? extraFilters(state, data) : null}
            {filtered ? (
              <Button variant="ghost" onClick={() => router.replace(window.location.pathname)}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={page?.data ?? []}
            columns={columns}
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={detailHref ? (row) => router.push(linkHref(detailHref(row))) : undefined}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption={title}
            empty={<EmptyState icon={Icons.package} title={filtered ? "Data tidak ditemukan" : emptyTitle} description={filtered ? "Coba kata kunci atau saringan lain." : emptyDescription} action={!filtered ? createButton : null} />}
          />
        )}
        <Pagination meta={page?.meta} onPageChange={(p) => update({ page: p }, { resetPage: false })} label={title.toLowerCase()} />
      </Card>
    </div>
  );
}

/** Kerangka halaman detail/form yang datanya dari satu GET admin. */
export function PageShell<D>({
  path,
  query,
  back,
  backLabel,
  title,
  summary,
  actions,
  children,
}: {
  path: string | null;
  query?: Record<string, string>;
  back: string;
  backLabel: string;
  title: (data: D | undefined) => ReactNode;
  summary?: (data: D) => ReactNode;
  actions?: (data: D) => ReactNode;
  children: (data: D) => ReactNode;
}) {
  const { data, error, refetch } = useAdminPage<D>(path, query);

  if (path === null) {
    return <EmptyState title="Data tidak dipilih" description="Buka dari daftar." />;
  }

  return (
    <div className="space-y-5">
      <PageHeader back={<BackLink href={back}>{backLabel}</BackLink>} title={title(data)} summary={data && summary ? summary(data) : null} actions={data && actions ? actions(data) : null} />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? children(data) : <PageSkeleton />}
    </div>
  );
}

/** Tombol aksi dokumen dengan konfirmasi. */
export function ActionButton({
  path,
  label,
  icon,
  confirm: confirmText,
  danger,
  variant = "secondary",
  ability,
  method = "POST",
}: {
  path: string;
  label: string;
  icon?: ReactNode;
  confirm?: { title: string; description: string; confirmLabel?: string };
  danger?: boolean;
  variant?: "primary" | "secondary" | "ghost" | "danger";
  ability?: string;
  method?: "POST" | "DELETE";
}) {
  const confirm = useConfirm();
  const action = useAdminAction();
  const run = async () => {
    if (confirmText) {
      const ok = await confirm({ title: confirmText.title, description: confirmText.description, confirmLabel: confirmText.confirmLabel ?? label, danger });
      if (!ok) return;
    }
    action.mutate({ method, path });
  };
  const button = (
    <Button type="button" variant={variant} size="sm" onClick={run} loading={action.isPending} className={danger && variant === "secondary" ? "text-red-600" : undefined}>
      {icon} {label}
    </Button>
  );
  return ability ? <Can ability={ability}>{button}</Can> : button;
}

/** Baris ringkasan angka di bawah tabel/form. */
export function TotalRow({ label, value, strong }: { label: ReactNode; value: ReactNode; strong?: boolean }) {
  return (
    <div className={cn("flex items-center justify-between gap-4 py-1.5 text-sm", strong ? "border-t border-line pt-2.5 font-semibold text-ink" : "text-stone-600")}>
      <span>{label}</span>
      <span className="tabular">{value}</span>
    </div>
  );
}

export function SourceLink({ url, label }: { url?: string | null; label?: string | null }) {
  if (!label) return <span className="text-stone-400">-</span>;
  return url ? (
    <Link href={linkHref(url)} className="text-brand-700 hover:underline">
      {label}
    </Link>
  ) : (
    <span>{label}</span>
  );
}

export { formatNumber };
