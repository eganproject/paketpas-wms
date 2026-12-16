"use client";

import type { ComponentType, ReactNode } from "react";
import { Icons } from "@/components/icons";
import { AgingTab, ProductsTab, ReturnsTab, ShippingTab, TeamTab, type AgingData, type ProductsData, type ReturnsData, type ShippingData, type TeamData } from "@/components/reports/owner/ops-tabs";
import { ProfitTab, SalesTab, type ProfitData, type SalesData } from "@/components/reports/owner/sales-tabs";
import type { TabProps } from "@/components/reports/owner/shared";
import { DateRangeInputs, ProductSheet } from "@/components/reports/report-kit";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { ErrorState, Skeleton } from "@/components/ui/feedback";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Tabs } from "@/components/ui/tabs";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";

type TabKey = "penjualan" | "laba" | "kirim" | "barang" | "retur" | "stok" | "tim";

interface OwnerReport {
  tab: TabKey;
  tabs: Record<TabKey, { label: string; icon: string }>;
  range: { from: string | null; to: string | null };
  data: unknown;
  per?: string;
  periods?: Record<string, string>;
  options?: { marketplaces: string[]; stores: string[] };
  marketplaces?: string[];
}

const TAB_ORDER: TabKey[] = ["penjualan", "laba", "kirim", "barang", "retur", "stok", "tim"];

const TAB_META: Record<TabKey, { label: string; icon: ComponentType<{ className?: string }> }> = {
  penjualan: { label: "Penjualan", icon: Icons.chart },
  laba: { label: "Laba Kotor", icon: Icons.trendingUp },
  kirim: { label: "Ketepatan Kirim", icon: Icons.clock },
  barang: { label: "Terlaris & Tidak Laku", icon: Icons.package },
  retur: { label: "Retur", icon: Icons.returnArrow },
  stok: { label: "Umur Stok", icon: Icons.layers },
  tim: { label: "Kinerja Tim", icon: Icons.users },
};

const DATE_LABEL: Partial<Record<TabKey, string>> = { kirim: "Tanggal batas kirim", retur: "Tanggal retur", tim: "Tanggal QC Kemas" };

function rangeLabel(range: { from: string | null; to: string | null }): string {
  const format = (iso: string) => iso.split("-").reverse().join("/");
  if (range.from && range.from === range.to) return format(range.from);
  if (range.from && range.to) return `${format(range.from)} – ${format(range.to)}`;
  if (range.from) return `sejak ${format(range.from)}`;
  return range.to ? `sampai ${format(range.to)}` : "semua tanggal";
}

export default function OwnerReportPage() {
  const { query, get, update, open } = useQueryState();
  const requested = (TAB_ORDER as string[]).includes(get("tab")) ? (get("tab") as TabKey) : "penjualan";
  const { data, isLoading, error, refetch } = useAdminPage<OwnerReport>("/admin/reports/ringkasan-bisnis", query);

  // Data yang tampil harus milik tab yang diminta; selama tab baru dimuat, tampilkan kerangka.
  const ready = data && data.tab === requested;
  const tab = requested;
  const range = data?.range ?? { from: null, to: null };
  const label = rangeLabel(range);

  const openProduct = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  /** Pindah tab: hanya periode yang ikut, saringan khusus tab lain dibuang. */
  const switchTab = (value: string) => {
    const cleared = Object.fromEntries(Object.keys(query).map((key) => [key, null]));
    update({ ...cleared, buka: null, tab: value === "penjualan" ? null : value, from: get("from") || null, to: get("to") || null }, { replace: false });
  };

  const tabProps = <T,>(): TabProps<T> => ({ data: data!.data as T, range, get, update, openProduct });

  let content: ReactNode = null;
  if (error) {
    content = <ErrorState error={error} onRetry={() => refetch()} />;
  } else if (!ready || isLoading) {
    content = (
      <div className="space-y-4" aria-busy="true">
        <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
          {Array.from({ length: 4 }).map((_, i) => (
            <Skeleton key={i} className="h-24" />
          ))}
        </div>
        <Skeleton className="h-64" />
      </div>
    );
  } else {
    switch (tab) {
      case "laba":
        content = <ProfitTab {...tabProps<ProfitData>()} marketplaces={data.marketplaces ?? []} />;
        break;
      case "kirim":
        content = <ShippingTab {...tabProps<ShippingData>()} rangeLabel={label} />;
        break;
      case "barang":
        content = <ProductsTab {...tabProps<ProductsData>()} rangeLabel={label} />;
        break;
      case "retur":
        content = <ReturnsTab {...tabProps<ReturnsData>()} />;
        break;
      case "stok":
        content = <AgingTab {...tabProps<AgingData>()} />;
        break;
      case "tim":
        content = <TeamTab {...tabProps<TeamData>()} />;
        break;
      default:
        content = <SalesTab {...tabProps<SalesData>()} periodLabel={data.periods?.[data.per ?? "hari"] ?? "Per Hari"} rangeLabel={label} />;
    }
  }

  const filters =
    tab !== "stok" ? (
      <Card className="mb-5 p-3 sm:p-4">
        <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
          <div>
            <p className="mb-1 text-xs text-stone-500">{DATE_LABEL[tab] ?? "Tanggal pesanan"}</p>
            <DateRangeInputs label={DATE_LABEL[tab] ?? "Tanggal pesanan"} from={get("from") || range.from || ""} to={get("to") || range.to || ""} onChange={(changes) => update(changes)} />
          </div>
          {tab === "penjualan" && data?.periods ? (
            <>
              <Select
                aria-label="Kelompokkan"
                value={data.per ?? "hari"}
                onChange={(e) => update({ per: e.target.value === "hari" ? null : e.target.value })}
                options={Object.entries(data.periods).map(([value, text]) => ({ value, label: text }))}
                className="sm:w-36"
              />
              {data.options && data.options.marketplaces.length > 1 ? (
                <Select
                  aria-label="Marketplace"
                  value={get("marketplace")}
                  onChange={(e) => update({ marketplace: e.target.value })}
                  placeholder="Semua marketplace"
                  options={data.options.marketplaces.map((value) => ({ value, label: value }))}
                  className="sm:w-44"
                />
              ) : null}
              {data.options && data.options.stores.length > 1 ? (
                <Select
                  aria-label="Toko"
                  value={get("store")}
                  onChange={(e) => update({ store: e.target.value })}
                  placeholder="Semua toko"
                  options={data.options.stores.map((value) => ({ value, label: value }))}
                  className="sm:w-44"
                />
              ) : null}
            </>
          ) : null}
          {tab === "kirim" ? (
            <Select
              aria-label="Jenis pesanan"
              value={get("jenis")}
              onChange={(e) => update({ jenis: e.target.value })}
              placeholder="PO dan Normal"
              options={[
                { value: "po", label: "Hanya PO" },
                { value: "normal", label: "Hanya Normal" },
              ]}
              className="sm:w-44"
            />
          ) : null}
        </div>
      </Card>
    ) : null;

  return (
    <div className="space-y-5">
      <PageHeader
        title="Ringkasan Bisnis"
        summary="Omzet, laba, ketepatan kirim, barang laku dan tidak laku, retur, nilai stok, dan kinerja tim dalam satu halaman."
        actions={
          <Button asChild variant="secondary">
            <a href={buildUrl("/admin/reports/ringkasan-bisnis/export", { ...query, tab })} download title={`Unduh isi tab ${TAB_META[tab].label} sesuai periode yang aktif`}>
              <Icons.download /> Unduh Excel
            </a>
          </Button>
        }
      />

      <Tabs
        value={tab}
        onValueChange={switchTab}
        tabs={TAB_ORDER.map((key) => {
          const Icon = TAB_META[key].icon;
          return {
            value: key,
            label: (
              <span className="inline-flex items-center gap-1.5">
                <Icon className="size-3.5" />
                {data?.tabs?.[key]?.label ?? TAB_META[key].label}
              </span>
            ),
            content:
              key === tab ? (
                <>
                  {filters}
                  {content}
                </>
              ) : null,
          };
        })}
      />

      <ProductSheet
        id={open}
        onClose={() => openProduct(null)}
        breadcrumb={
          <>
            Ringkasan Bisnis <span className="text-stone-300">/</span> <span className="text-ink">#{open}</span>
          </>
        }
      />
    </div>
  );
}
