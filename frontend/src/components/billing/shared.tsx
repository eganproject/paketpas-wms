"use client";

import type { BadgeTone } from "@/components/ui/badge";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

export interface PlanData {
  id: number;
  code: string;
  name: string;
  description: string | null;
  price_monthly: number;
  price_yearly: number;
  trial_days: number | null;
  max_stores: number | null;
  max_users: number | null;
  max_orders_per_month: number | null;
  max_skus: number | null;
  is_active: boolean;
  sort_order: number;
  /** Kode modul yang dibuka paket ini (mis. "attendance"). */
  modules?: string[] | null;
  subscriptions_count?: number;
  updated_at?: string | null;
}

export type SubscriptionStatus = "trialing" | "active" | "past_due" | "suspended" | "cancelled";

export interface SubscriptionData {
  id: number;
  tenant_id: number;
  plan_id: number;
  billing_cycle: string;
  status: SubscriptionStatus;
  trial_ends_at: string | null;
  current_period_start: string | null;
  current_period_end: string | null;
  grace_ends_at: string | null;
  cancel_at_period_end: boolean;
  status_label: string | null;
  cycle_label: string | null;
  is_read_only: boolean | null;
  paid_through: string | null;
  plan?: PlanData | null;
}

export interface PaymentData {
  id: number;
  tenant_id: number;
  invoice_id: number;
  amount: number;
  status: string;
  status_label: string | null;
  reference: string | null;
  note: string | null;
  created_at: string | null;
  invoice?: InvoiceData | null;
}

export interface InvoiceData {
  id: number;
  tenant_id: number;
  number: string;
  status: "open" | "paid" | "void" | string;
  status_label: string | null;
  is_open: boolean | null;
  total: number;
  period_start: string;
  period_end: string;
  due_at: string;
  issued_at: string | null;
  /** subscription = tagihan periode; one_time = sekali bayar (implementasi). */
  kind?: "subscription" | "one_time" | string;
  kind_label?: string | null;
  payments?: PaymentData[];
}

/** Kolom periode invoice: tagihan sekali bayar tidak punya periode. */
export function invoicePeriodLabel(invoice: Pick<InvoiceData, "kind" | "period_start" | "period_end">, format: (value: string) => string): string {
  if (invoice.kind === "one_time") return "Sekali bayar";
  return `${format(invoice.period_start)} s/d ${format(invoice.period_end)}`;
}

export interface UsageRow {
  metric: string;
  label: string;
  used: number;
  limit: number | null;
  percent: number | null;
  level: "ok" | "warn" | "full" | "over";
  hard: boolean;
}

export const CYCLES: Record<string, string> = { monthly: "Bulanan", yearly: "Tahunan" };

export const SUBSCRIPTION_TONE: Record<string, BadgeTone> = {
  trialing: "info",
  active: "success",
  past_due: "warning",
  suspended: "danger",
  cancelled: "neutral",
};

export const INVOICE_TONE: Record<string, BadgeTone> = { open: "warning", paid: "success", void: "neutral" };

export function planPrice(plan: Pick<PlanData, "price_monthly" | "price_yearly"> | null | undefined, cycle: string): number {
  if (!plan) return 0;
  return cycle === "yearly" ? plan.price_yearly : plan.price_monthly;
}

/** Sama dengan Invoice::rupiah(): "Rp 1.250.000". */
export function rupiah(amount: number | null | undefined): string {
  return `Rp ${formatNumber(Math.round(Number(amount ?? 0)))}`;
}

const LEVEL_STYLE: Record<UsageRow["level"], { bar: string; text: string }> = {
  ok: { bar: "bg-green-500", text: "text-stone-500" },
  warn: { bar: "bg-amber-500", text: "text-amber-700" },
  full: { bar: "bg-red-500", text: "text-red-700" },
  over: { bar: "bg-red-600", text: "text-red-700" },
};

export function UsageMeterRow({ row }: { row: UsageRow }) {
  const style = LEVEL_STYLE[row.level] ?? LEVEL_STYLE.ok;
  return (
    <div data-usage-row={row.metric}>
      <div className="flex items-baseline justify-between gap-2 text-sm">
        <span className="text-stone-700">{row.label}</span>
        <span className={cn("tabular-nums", style.text)}>
          {formatNumber(row.used)} / {row.limit === null ? "tanpa batas" : formatNumber(row.limit)}
        </span>
      </div>
      {row.limit !== null ? (
        <div
          className="mt-1 h-2 rounded-full bg-stone-100"
          role="meter"
          aria-label={row.label}
          aria-valuemin={0}
          aria-valuemax={row.limit}
          aria-valuenow={Math.min(row.used, row.limit)}
        >
          <div className={cn("h-2 rounded-full", style.bar)} style={{ width: `${Math.min(100, row.percent ?? 0)}%` }} />
        </div>
      ) : null}
      {row.level === "warn" ? (
        <p className="mt-1 text-xs text-amber-700">Mendekati batas paket.</p>
      ) : row.level === "full" || row.level === "over" ? (
        <p className="mt-1 text-xs text-red-700">
          {row.hard ? "Batas tercapai: tidak bisa menambah lagi." : "Batas terlewati: pesanan tetap diproses, pertimbangkan naik paket."}
        </p>
      ) : null}
    </div>
  );
}

/** Nama modul yang dibuka paket, mis. "Absensi & Karyawan". */
export function planModuleLabels(plan: Pick<PlanData, "modules"> | null | undefined, catalog: { code: string; label: string }[] = []): string[] {
  const codes = plan?.modules ?? [];
  return catalog.filter((m) => codes.includes(m.code)).map((m) => m.label);
}
