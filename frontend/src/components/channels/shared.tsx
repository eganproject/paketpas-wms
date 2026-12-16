"use client";

import type { ReactNode } from "react";
import { Select } from "@/components/ui/input";
import type { BadgeTone } from "@/components/ui/badge";
import { cn } from "@/lib/utils";

/** Toko marketplace seperti dikirim Laravel (ChannelAccount + frontendAttributes). Kolom bisa tidak ada bila tidak di-select. */
export interface ChannelAccountRow {
  id: number;
  stock_warehouse_id?: number | null;
  name: string;
  channel?: string;
  marketplace?: string;
  channel_label?: string;
  environment?: string;
  environment_label?: string;
  external_shop_id?: string;
  region?: string | null;
  status?: string;
  status_label?: string;
  status_tone?: BadgeTone;
  is_throttled?: boolean;
  is_active?: boolean;
  order_sync_enabled?: boolean;
  stock_push_enabled?: boolean;
  price_push_enabled?: boolean;
  access_token_expires_at?: string | null;
  last_order_poll_at?: string | null;
  last_webhook_at?: string | null;
  last_stock_push_at?: string | null;
  last_price_push_at?: string | null;
  last_error?: string | null;
  listings_count?: number;
  mapped_count?: number;
  pending_returns_count?: number;
  stock_allocation_mode?: "percent" | "fixed" | null;
  stock_allocation_value?: number | null;
  allocation_label?: string;
}

export interface ProductRef {
  id: number;
  sku: string;
  name: string;
}

const MARKS: Record<string, [string, string]> = {
  shopee: ["S", "bg-[#ee4d2d] text-white"],
  tiktok: ["T", "bg-ink text-white"],
  tokopedia: ["T", "bg-[#03ac0e] text-white"],
  lazada: ["L", "bg-[#0f146d] text-white"],
};

/** Kunci marketplace dari nama channel (sama dengan OrderController::marketplaceKey). */
export function marketplaceKey(channel: string | null | undefined): string {
  const value = (channel ?? "").toLowerCase();
  if (value.includes("tiktok")) return "tiktok";
  if (value.includes("shopee")) return "shopee";
  if (value.includes("tokopedia") || value.includes("tokped")) return "tokopedia";
  if (value.includes("lazada")) return "lazada";
  return "other";
}

/** Tanda kecil marketplace (huruf awal berwarna), pengganti logo resmi. */
export function MarketplaceMark({ channel, marketplace, className }: { channel?: string | null; marketplace?: string | null; className?: string }) {
  const key = marketplace ?? marketplaceKey(channel);
  const [letter, tone] = MARKS[key] ?? [((channel ?? "").slice(0, 1) || "?").toUpperCase(), "bg-stone-200 text-stone-700"];
  return (
    <span
      className={cn("inline-flex size-4 shrink-0 items-center justify-center rounded-[4px] text-[10px] leading-none font-bold", tone, className)}
      title={channel ?? "Tanpa marketplace"}
      aria-hidden="true"
    >
      {letter}
    </span>
  );
}

/** Pilihan toko untuk saringan. */
export function AccountSelect({
  accounts,
  value,
  onChange,
  placeholder = "Semua toko",
  className,
  label = "Toko",
}: {
  accounts: Array<Pick<ChannelAccountRow, "id" | "name">>;
  value: string;
  onChange: (value: string) => void;
  placeholder?: string | null;
  className?: string;
  label?: string;
}) {
  return (
    <Select
      aria-label={label}
      value={value}
      onChange={(event) => onChange(event.target.value)}
      placeholder={placeholder ?? undefined}
      options={accounts.map((account) => ({ value: String(account.id), label: account.name }))}
      className={cn("sm:w-52", className)}
    />
  );
}

/** Rupiah seperti Blade di halaman laba: "Rp 1.250.000", null → "-". */
export function rupiah(value: unknown): string {
  if (value === null || value === undefined || value === "") return "-";
  const n = Number(value);
  if (!Number.isFinite(n)) return "-";
  return `${n < 0 ? "-" : ""}Rp ${new Intl.NumberFormat("id-ID", { maximumFractionDigits: 0 }).format(Math.abs(Math.round(n)))}`;
}

/** Galat pertama untuk kunci array Laravel ("base.12") atau kunci biasa. */
export function firstError(errors: Record<string, string[]>, keys: string[]): string | undefined {
  for (const key of keys) {
    if (errors[key]?.length) return errors[key][0];
    const nested = Object.keys(errors).find((k) => k.startsWith(`${key}.`));
    if (nested) return errors[nested][0];
  }
  return undefined;
}

/** Bagian kecil berjudul di dalam kartu (judul + keterangan). */
export function CardTitle({ title, description, aside }: { title: ReactNode; description?: ReactNode; aside?: ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-2">
      <div className="min-w-0">
        <h2 className="text-[15px] font-semibold text-ink">{title}</h2>
        {description ? <p className="mt-0.5 text-[13px] text-stone-500">{description}</p> : null}
      </div>
      {aside ? <div className="shrink-0">{aside}</div> : null}
    </div>
  );
}
