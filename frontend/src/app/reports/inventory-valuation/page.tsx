"use client";

import Link from "next/link";
import { Card } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { formatQty, num } from "@/components/manufacturing/kit";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber, formatRupiah } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { Paginated } from "@/lib/types";

interface StockRow {
  id: number;
  sku?: string;
  code?: string;
  name: string;
  unit: string | null;
  stock: number;
  damaged_stock?: number;
  cost?: number | null;
  total_cost?: number;
}

interface HppRow {
  product_id: number;
  sku: string;
  name: string;
  unit: string | null;
  bom_id: number;
  standard_cost?: number;
  last_unit_cost?: number | null;
  last_order_id: number | null;
  cost?: number | null;
}

interface Data {
  tab: "goods" | "materials" | "hpp";
  materials_enabled: boolean;
  production_enabled: boolean;
  /** Metode HPP barang jadi (modul Batch & Kedaluwarsa). */
  costing_label?: string;
  summary: { goods?: number; materials?: number; wip?: number; total?: number; goods_without_cost: number };
  rows: Paginated<StockRow> | HppRow[];
}

const money = (v: unknown) => (v === undefined ? "-" : v === null ? "-" : formatRupiah(num(v)));

export default function InventoryValuationPage() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<Data>("/admin/reports/inventory-valuation", query);
  const tab = data?.tab ?? (get("tab") || "goods");
  const paged = data && !Array.isArray(data.rows) ? data.rows : undefined;

  const stockTable = (kind: "goods" | "materials") => (
    <Card className="overflow-hidden">
      <div className="border-b border-line p-3 sm:p-4">
        <Toolbar>
          <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder={kind === "goods" ? "Cari SKU atau nama barang…" : "Cari kode atau nama bahan…"} className="min-w-0 flex-1" />
        </Toolbar>
      </div>
      <DataTable<StockRow>
        rows={paged?.data ?? []}
        rowKey={(r) => r.id}
        loading={isLoading}
        caption="Nilai persediaan"
        sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
        onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
        columns={[
          {
            key: "name",
            header: kind === "goods" ? "Barang" : "Bahan",
            sortKey: kind === "goods" ? "name" : undefined,
            primary: true,
            cell: (r) => (
              <div>
                <p className="font-medium text-ink">{r.name}</p>
                <p className="font-mono text-xs text-stone-500">{r.sku ?? r.code}</p>
              </div>
            ),
          },
          { key: "stock", header: "Stok", sortKey: kind === "goods" ? "stock" : undefined, align: "right", cell: (r) => formatQty(r.stock, r.unit) },
          ...(kind === "goods" ? [{ key: "damaged", header: "Karantina", align: "right" as const, cell: (r: StockRow) => formatQty(r.damaged_stock), hideOnMobile: true }] : []),
          { key: "cost", header: "HPP rata-rata", sortKey: kind === "goods" ? "cost" : undefined, align: "right", cell: (r) => (r.cost === null || !num(r.cost) ? <span className="text-amber-700">Belum ada</span> : money(r.cost)) },
          { key: "value", header: "Nilai", sortKey: kind === "goods" ? "value" : undefined, align: "right", cell: (r) => money(r.total_cost) },
        ]}
      />
      <Pagination meta={paged?.meta} onPageChange={(p) => update({ page: p }, { resetPage: false })} label="persediaan" />
    </Card>
  );

  const hppRows = data && Array.isArray(data.rows) ? data.rows : [];
  const hppTable = (
    <Card className="overflow-hidden">
      <div className="border-b border-line p-3 sm:p-4">
        <p className="text-sm text-stone-600">HPP standar dihitung dari resep dengan harga bahan saat ini. HPP produksi terakhir adalah biaya nyata per pcs pada produksi terakhir yang selesai.</p>
      </div>
      <DataTable<HppRow>
        rows={hppRows}
        rowKey={(r) => r.product_id}
        loading={isLoading}
        caption="HPP barang jadi"
        columns={[
          {
            key: "name",
            header: "Barang",
            primary: true,
            cell: (r) => (
              <Link href={linkHref(`/admin/boms/${r.bom_id}`)} className="hover:underline">
                <p className="font-medium text-ink">{r.name}</p>
                <p className="font-mono text-xs text-stone-500">{r.sku}</p>
              </Link>
            ),
          },
          { key: "standard", header: "HPP standar", align: "right", cell: (r) => money(r.standard_cost) },
          {
            key: "last",
            header: "Produksi terakhir",
            align: "right",
            cell: (r) => (r.last_order_id ? <Link className="text-brand-700 hover:underline" href={linkHref(`/admin/production-orders/${r.last_order_id}`)}>{money(r.last_unit_cost)}</Link> : "-"),
          },
          { key: "avg", header: "HPP di stok", align: "right", cell: (r) => money(r.cost) },
        ]}
        empty={<p className="p-6 text-center text-sm text-stone-500">Belum ada resep barang jadi.</p>}
      />
    </Card>
  );

  return (
    <div className="space-y-5">
      <PageHeader title="Nilai Persediaan & HPP" summary={`Nilai stok saat ini memakai HPP ${data?.costing_label ?? "rata-rata bergerak"}.`} />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : null}
      {data ? (
        <StatGrid>
          <StatCard label="Barang jadi" value={money(data.summary.goods)} hint={data.summary.goods_without_cost ? `${formatNumber(data.summary.goods_without_cost)} barang berstok belum punya HPP` : "Termasuk stok karantina"} tone={data.summary.goods_without_cost ? "warning" : "neutral"} />
          {data.materials_enabled ? <StatCard label="Bahan baku" value={money(data.summary.materials)} /> : null}
          {data.production_enabled ? <StatCard label="Barang dalam proses (WIP)" value={money(data.summary.wip)} /> : null}
          <StatCard label="Total persediaan" value={money(data.summary.total)} tone="brand" />
        </StatGrid>
      ) : null}
      <Tabs
        value={tab}
        onValueChange={(next) => update({ tab: next, search: "", sort: "", dir: "" })}
        tabs={[
          { value: "goods", label: "Barang Jadi", content: stockTable("goods") },
          { value: "materials", label: "Bahan Baku", content: stockTable("materials"), hidden: !data?.materials_enabled },
          { value: "hpp", label: "HPP per Barang", content: hppTable, hidden: !data?.production_enabled },
        ]}
      />
    </div>
  );
}
