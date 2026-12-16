"use client";

/**
 * Bagian yang dipakai bersama halaman penyesuaian stok, stok opname,
 * penerimaan retur, dan barang rusak: status persetujuan, tombol
 * setujui/tarik kembali, saringan tanggal, dan pemuat halaman dokumen yang
 * mengikuti redirect Laravel.
 */

import { keepPreviousData, useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge, type BadgeTone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { getView, type Query } from "@/lib/api";
import { showFlash } from "@/lib/flash";
import { formatDateTime, formatRelative, todayIso } from "@/lib/format";
import { adminToApp, linkHref } from "@/lib/routes";
import type { ViewResponse } from "@/lib/types";
import { cn } from "@/lib/utils";

const TZ = "Asia/Jakarta";

/* ------------------------------------------------------------ format -- */

/** Tanggal dari JSON Laravel (ISO, UTC) menjadi YYYY-MM-DD menurut Jakarta, untuk kolom <input type="date">. */
export function isoDate(value: unknown): string {
  if (typeof value !== "string" || !value) return "";
  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return value;
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? "" : new Intl.DateTimeFormat("en-CA", { timeZone: TZ }).format(d);
}

/** Selisih bertanda: +2, -1, 0. */
export function signed(value: number | null | undefined): string {
  const n = Number(value ?? 0);
  if (n > 0) return `+${n.toLocaleString("id-ID")}`;
  if (n < 0) return `-${Math.abs(n).toLocaleString("id-ID")}`;
  return "0";
}

export function differenceClass(value: number | null | undefined): string {
  const n = Number(value ?? 0);
  return n > 0 ? "text-emerald-700" : n < 0 ? "text-red-600" : "text-stone-500";
}

/** Varian badge Laravel (success, warning, danger, info, neutral, outline, dark) → tone Badge. */
export function toneFromVariant(variant: string | null | undefined): BadgeTone {
  switch (variant) {
    case "success":
      return "success";
    case "warning":
      return "warning";
    case "danger":
      return "danger";
    case "info":
      return "info";
    case "dark":
      return "dark";
    default:
      return "neutral";
  }
}

/* ------------------------------------------------------- persetujuan -- */

export interface PersonRef {
  id: number;
  name: string;
}

export interface ApprovalDoc {
  id: number;
  code: string;
  status: string;
  status_label: string;
  status_variant: string;
  is_editable: boolean;
  is_draft: boolean;
  is_pending: boolean;
  is_rejected: boolean;
  is_posted: boolean;
  submitted_at: string | null;
  approved_at: string | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  submitter?: PersonRef | null;
  approver?: PersonRef | null;
  rejecter?: PersonRef | null;
}

export function StatusBadge({ doc, label }: { doc: Pick<ApprovalDoc, "status_label" | "status_variant" | "is_pending" | "is_posted" | "is_rejected">; label?: string }) {
  const Icon = doc.is_posted ? Icons.circleCheck : doc.is_pending ? Icons.clock : doc.is_rejected ? Icons.circleX : null;
  return (
    <Badge tone={toneFromVariant(doc.status_variant)}>
      {Icon ? <Icon className="size-3" aria-hidden="true" /> : null}
      {label ?? doc.status_label}
    </Badge>
  );
}

/** Kotak status persetujuan, sama isinya dengan partial approval-status Blade. */
export function ApprovalStatus({ doc }: { doc: ApprovalDoc }) {
  const tone = doc.is_posted
    ? "bg-emerald-50 ring-emerald-200"
    : doc.is_pending
      ? "bg-amber-50 ring-amber-200"
      : doc.is_rejected
        ? "bg-red-50 ring-red-200"
        : "bg-stone-50 ring-stone-200";
  const Icon = doc.is_posted ? Icons.circleCheck : doc.is_pending ? Icons.clock : doc.is_rejected ? Icons.circleX : Icons.clipboard;
  const iconTone = doc.is_posted ? "text-emerald-600" : doc.is_pending ? "text-amber-600" : doc.is_rejected ? "text-red-600" : "text-stone-400";
  const titleTone = doc.is_posted ? "text-emerald-700" : doc.is_pending ? "text-amber-800" : doc.is_rejected ? "text-red-700" : "text-ink";

  return (
    <div className={cn("rounded-xl p-4 ring-1 ring-inset", tone)}>
      <div className="flex items-center gap-2">
        <Icon className={cn("size-5", iconTone)} aria-hidden="true" />
        <p className={cn("text-sm font-semibold", titleTone)}>{doc.status_label}</p>
      </div>
      <p className="mt-1.5 text-xs text-stone-600">
        {doc.is_posted ? (
          <>
            Disetujui {formatDateTime(doc.approved_at, "")}
            {doc.approver ? ` oleh ${doc.approver.name}` : ""} · stok sudah diperbarui.
          </>
        ) : doc.is_pending ? (
          <>
            Diajukan {formatRelative(doc.submitted_at)}
            {doc.submitter ? ` oleh ${doc.submitter.name}` : ""}. Stok belum berubah sampai disetujui.
          </>
        ) : doc.is_rejected ? (
          <>
            Ditolak {formatDateTime(doc.rejected_at, "")}
            {doc.rejecter ? ` oleh ${doc.rejecter.name}` : ""}.
          </>
        ) : (
          "Belum diajukan. Stok belum berubah."
        )}
      </p>
      {doc.is_posted ? (
        <p className="mt-2 rounded-lg bg-white/70 px-3 py-2 text-xs text-emerald-800 ring-1 ring-inset ring-emerald-200">
          Dokumen ini final dan tidak bisa diubah lagi.{" "}
          <Can ability="adjustments.create" fallback="Bila angkanya keliru, ajukan penyesuaian stok ke petugas berwenang.">
            Bila angkanya keliru, buat{" "}
            <Link href="/adjustments/create" className="font-semibold underline underline-offset-2">
              penyesuaian stok
            </Link>
            .
          </Can>
        </p>
      ) : null}
      {doc.is_rejected && doc.rejection_reason ? (
        <p className="mt-2 rounded-lg bg-white/70 px-3 py-2 text-xs text-red-800 ring-1 ring-inset ring-red-200">
          <span className="font-semibold">Alasan:</span> {doc.rejection_reason}
        </p>
      ) : null}
    </div>
  );
}

/**
 * Tombol Setujui dan Tarik Kembali untuk dokumen yang sedang diajukan
 * (partial approval-actions Blade). `prefix` = adjustments | opnames | returns | disposals.
 */
export function ApprovalActions({ doc, prefix }: { doc: ApprovalDoc; prefix: string }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });

  if (!doc.is_pending) return null;

  const run = async (kind: "approve" | "withdraw") => {
    const ok = await confirm(
      kind === "approve"
        ? { title: "Setujui dokumen ini?", description: "Stok langsung berubah sesuai dokumen dan persetujuan tidak bisa dibatalkan.", confirmLabel: "Ya, setujui" }
        : { title: "Tarik kembali pengajuan ini?", description: "Dokumen kembali menjadi draft dan bisa diubah lagi.", confirmLabel: "Ya, tarik kembali" },
    );
    if (!ok) return;
    action.mutate({ method: "POST", path: `/admin/${prefix}/${doc.id}/${kind}` });
  };

  return (
    <>
      {can(`${prefix}.approve`) ? (
        <Button onClick={() => run("approve")} loading={action.isPending && action.variables?.path.endsWith("/approve")}>
          <Icons.check /> Setujui
        </Button>
      ) : null}
      {can(`${prefix}.post`) ? (
        <Button variant="secondary" onClick={() => run("withdraw")} loading={action.isPending && action.variables?.path.endsWith("/withdraw")}>
          <Icons.refresh /> Tarik Kembali
        </Button>
      ) : null}
    </>
  );
}

/** Daftar alasan dokumen belum bisa diproses. */
export function Blockers({ items }: { items: string[] | null | undefined }) {
  if (!items || items.length === 0) return null;
  return (
    <ul className="space-y-1.5 rounded-xl bg-amber-50 px-3 py-2.5 text-xs text-amber-800 ring-1 ring-inset ring-amber-200">
      {items.map((item) => (
        <li key={item} className="flex items-start gap-2">
          <Icons.alert className="mt-px size-3.5 shrink-0" aria-hidden="true" />
          <span>{item}</span>
        </li>
      ))}
    </ul>
  );
}

/* ----------------------------------------------------- pemuat halaman -- */

/**
 * Seperti useAdminPage, tetapi ikut pindah halaman bila Laravel menjawab
 * redirect (mis. halaman ubah untuk dokumen yang sudah diajukan, atau stasiun
 * hitung untuk sesi yang sudah ditutup).
 */
export function useDocumentPage<T>(path: string | null, query?: Query, options: { refetchInterval?: number | false; refetchOnWindowFocus?: boolean } = {}) {
  const router = useRouter();
  const result = useQuery<ViewResponse<T> & { redirect?: string }>({
    queryKey: ["admin", path, query ?? {}],
    queryFn: () => getView<T>(path as string, query) as Promise<ViewResponse<T> & { redirect?: string }>,
    enabled: path !== null,
    refetchInterval: options.refetchInterval,
    refetchOnWindowFocus: options.refetchOnWindowFocus,
    // Saringan/halaman lain dari dokumen yang sama: tampilan lama tetap terlihat selama memuat.
    placeholderData: (previous, previousQuery) => (previousQuery?.queryKey[1] === path ? keepPreviousData(previous) : undefined),
  });

  const handled = useRef<unknown>(null);
  const raw = result.data;
  useEffect(() => {
    if (!raw || handled.current === raw) return;
    handled.current = raw;
    if (raw.flash && Object.keys(raw.flash).length) showFlash(raw.flash);
    if (typeof raw.redirect === "string") {
      const app = adminToApp(raw.redirect);
      if (app) router.replace(linkHref(app));
      else window.location.assign(raw.redirect);
    }
  }, [raw, router]);

  return {
    ...result,
    data: raw && !raw.redirect ? raw.data : undefined,
    redirecting: Boolean(raw?.redirect),
  };
}

/* ----------------------------------------------------- saringan tanggal -- */

function shiftDays(iso: string, days: number): string {
  const d = new Date(`${iso}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

/**
 * Saringan rentang tanggal (x-ui.date-filter). Tanpa from/to Laravel memakai
 * hari ini; "Semua" dikirim sebagai range=semua.
 */
export function DateRangeFilter({
  label = "Rentang tanggal",
  get,
  update,
  allowAll = true,
}: {
  label?: string;
  get: (key: string) => string;
  update: (changes: Record<string, string | null>) => void;
  allowAll?: boolean;
}) {
  const today = todayIso();
  const all = get("range") === "semua";
  const from = all ? "" : get("from") || (get("to") ? "" : today);
  const to = all ? "" : get("to") || (get("from") ? "" : today);
  const [open, setOpen] = useState(false);

  const presets: Array<{ key: string; label: string; from: string | null; to: string | null; range?: string }> = [
    { key: "today", label: "Hari ini", from: today, to: today },
    { key: "7", label: "7 hari", from: shiftDays(today, -6), to: today },
    { key: "month", label: "Bulan ini", from: `${today.slice(0, 8)}01`, to: today },
  ];
  if (allowAll) presets.push({ key: "all", label: "Semua", from: null, to: null, range: "semua" });

  const active = all ? "all" : presets.find((p) => p.from === from && p.to === to)?.key ?? "custom";

  return (
    <div className="flex flex-col gap-1.5">
      <span className="text-xs font-medium text-stone-500">{label}</span>
      <div className="flex flex-wrap items-center gap-1.5" role="group" aria-label={label}>
        {presets.map((preset) => (
          <button
            key={preset.key}
            type="button"
            aria-pressed={active === preset.key}
            onClick={() => {
              setOpen(false);
              update(preset.range ? { range: preset.range, from: null, to: null } : { range: null, from: preset.from, to: preset.to });
            }}
            className={cn(
              "h-8 rounded-full px-3 text-xs font-medium ring-1 ring-inset transition-colors",
              active === preset.key ? "bg-ink text-white ring-ink" : "bg-white text-stone-600 ring-line hover:bg-stone-50",
            )}
          >
            {preset.label}
          </button>
        ))}
        <button
          type="button"
          aria-expanded={open || active === "custom"}
          onClick={() => setOpen((v) => !v)}
          className={cn(
            "inline-flex h-8 items-center gap-1 rounded-full px-3 text-xs font-medium ring-1 ring-inset transition-colors",
            active === "custom" ? "bg-ink text-white ring-ink" : "bg-white text-stone-600 ring-line hover:bg-stone-50",
          )}
        >
          <Icons.calendar className="size-3.5" aria-hidden="true" />
          {active === "custom" ? `${from || "…"} s/d ${to || "…"}` : "Pilih tanggal"}
        </button>
      </div>
      {open || active === "custom" ? (
        <div className="flex flex-wrap items-center gap-2">
          <Input type="date" aria-label="Dari tanggal" value={from} max={to || undefined} onChange={(e) => update({ range: null, from: e.target.value || null, to: to || null })} className="h-9 w-auto" />
          <span className="text-xs text-stone-400">s/d</span>
          <Input type="date" aria-label="Sampai tanggal" value={to} min={from || undefined} onChange={(e) => update({ range: null, from: from || null, to: e.target.value || null })} className="h-9 w-auto" />
        </div>
      ) : null}
    </div>
  );
}

/** Tombol kembali di header halaman detail. */
export function BackLink({ href, label }: { href: string; label: string }) {
  return (
    <Link href={href} className="inline-flex items-center gap-1 text-[13px] text-stone-500 hover:text-ink">
      <Icons.chevronLeft className="size-4" aria-hidden="true" /> {label}
    </Link>
  );
}

/** Baris label dan nilai di kartu status samping. */
export function InfoRow({ label, children }: { label: ReactNode; children: ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-3 text-sm">
      <dt className="text-stone-500">{label}</dt>
      <dd className="min-w-0 text-right font-medium text-ink">{children}</dd>
    </div>
  );
}

/**
 * Ikuti redirect Laravel hanya bila tujuannya halaman admin. Redirect back()
 * mengarah ke Referer (alamat tampilan ini sendiri), jadi cukup tetap di sini.
 */
export function useAdminRedirect() {
  const router = useRouter();
  return (target: unknown) => {
    if (typeof target !== "string" || !target.startsWith("/admin")) return;
    const app = adminToApp(target);
    if (app === null) {
      window.location.assign(target);
      return;
    }
    if (app !== `${window.location.pathname}${window.location.search}`) router.push(linkHref(app));
  };
}
