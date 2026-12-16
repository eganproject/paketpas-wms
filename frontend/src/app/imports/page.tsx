"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { ImportTabs } from "@/components/imports/import-tabs";
import { ShipmentOrderCard } from "@/components/imports/shipment-order-card";
import { DateRangeFilter } from "@/components/orders/date-range-filter";
import type { ShipmentOrderRow } from "@/components/orders/types";
import { pickFilled } from "@/components/orders/utils";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface ImportsIndex {
  orders: Paginated<ShipmentOrderRow>;
  marketplaces: string[];
  couriers: string[];
  summary: { orders: number; items: number; unmatched: number; batches: number };
}

const REMATCH_KEYS = ["search", "marketplace", "courier", "match", "from", "to"] as const;

export default function ImportsPage() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<ImportsIndex>("/admin/imports", query);
  const rematch = useAdminAction({ followRedirect: false });
  const summary = data?.summary;
  const orders = data?.orders.data ?? [];
  const filters = pickFilled(query, REMATCH_KEYS);
  const filtered = ["search", "marketplace", "match", "courier", "from", "to", "range"].some((key) => get(key));

  const uploadButton = (
    <Can ability="imports.create">
      <Button asChild variant="primary">
        <Link href="/imports/create">
          <Icons.plus /> Unggah Berkas Resi
        </Link>
      </Button>
    </Can>
  );

  return (
    <div className="space-y-5">
      <PageHeader title="Import Resi" summary="Data resi hasil ekspor TikTok Shop dan Shopee yang dipakai saat QC Kemas dan retur." actions={uploadButton} />

      <ImportTabs current="index" batchCount={summary?.batches} />

      <StatGrid>
        <StatCard label="Resi Terdata" value={summary ? formatNumber(summary.orders) : "…"} hint="Siap dipakai saat scan" icon={<Icons.clipboard />} tone="brand" />
        <StatCard label="Baris Barang" value={summary ? formatNumber(summary.items) : "…"} hint="Total baris SKU" icon={<Icons.package />} />
        <StatCard label="SKU Belum Cocok" value={summary ? formatNumber(summary.unmatched) : "…"} hint="Belum ada di master barang" icon={<Icons.warning />} tone={summary?.unmatched ? "warning" : "neutral"} />
        <StatCard label="Berkas Import" value={summary ? formatNumber(summary.batches) : "…"} hint="Lihat tab Riwayat Import" icon={<Icons.history />} href="/imports/batches" />
      </StatGrid>

      {summary && summary.unmatched > 0 ? (
        <div className="flex flex-col gap-3 rounded-[var(--radius-card)] border border-amber-200 bg-amber-50 p-4 sm:flex-row sm:items-start">
          <Icons.warning className="mt-0.5 size-5 shrink-0 text-amber-600" aria-hidden="true" />
          <div className="min-w-0 flex-1">
            <p className="text-sm font-semibold text-amber-900">{formatNumber(summary.unmatched)} baris memiliki SKU yang belum terdaftar</p>
            <p className="mt-0.5 text-xs text-amber-800">
              Pesanan dengan SKU tak dikenal tidak bisa menarik barang otomatis saat scan. Daftarkan SKU-nya di menu Barang, lalu cocokkan ulang — pencocokan hanya terjadi saat berkas diunggah, jadi barang yang baru didaftarkan tidak terbaca dengan sendirinya.
            </p>
          </div>
          <div className="flex shrink-0 flex-wrap items-center gap-2">
            <Button variant="secondary" size="sm" onClick={() => update({ match: "unmatched" })}>
              Lihat
            </Button>
            <Can ability="imports.create">
              <Button size="sm" loading={rematch.isPending} onClick={() => rematch.mutate({ method: "POST", path: "/admin/imports/rematch", body: filters })}>
                <Icons.refresh /> Cocokkan Ulang Semua
              </Button>
            </Can>
          </div>
        </div>
      ) : null}

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nomor resi, pesanan, SKU, atau pembeli..." className="min-w-0 flex-1" />
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:flex">
              <Select
                aria-label="Channel"
                value={get("marketplace")}
                onChange={(e) => update({ marketplace: e.target.value })}
                placeholder="Semua channel"
                options={(data?.marketplaces ?? []).map((m) => ({ value: m, label: m }))}
                className="lg:w-40"
              />
              <Select
                aria-label="Ekspedisi"
                value={get("courier")}
                onChange={(e) => update({ courier: e.target.value })}
                placeholder="Semua ekspedisi"
                options={(data?.couriers ?? []).map((c) => ({ value: c, label: c }))}
                className="lg:w-44"
              />
              <Select
                aria-label="Kecocokan SKU"
                value={get("match")}
                onChange={(e) => update({ match: e.target.value })}
                placeholder="Semua SKU"
                options={[
                  { value: "matched", label: "SKU cocok semua" },
                  { value: "unmatched", label: "Ada SKU belum cocok" },
                ]}
                className="col-span-2 sm:col-span-1 lg:w-44"
              />
            </div>
          </Toolbar>
          <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <DateRangeFilter label="Tanggal unggah berkas" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, marketplace: null, match: null, courier: null, from: null, to: null, range: null })}>
                <Icons.refresh /> Reset filter
              </Button>
            ) : null}
          </div>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : isLoading || (isFetching && !data) ? (
          <div className="space-y-3 p-4" aria-busy="true">
            {Array.from({ length: 3 }).map((_, i) => (
              <Skeleton key={i} className="h-24 w-full" />
            ))}
          </div>
        ) : orders.length === 0 ? (
          <EmptyState icon={Icons.clipboard} title="Belum ada data resi" description="Import berkas ekspor pesanan TikTok Shop atau Shopee agar resi bisa dipakai saat scan." action={uploadButton} />
        ) : (
          <ul className={cn("divide-y divide-line", isFetching && "opacity-70")} aria-label="Daftar resi">
            {orders.map((order) => (
              <ShipmentOrderCard key={order.id} order={order} rematchFilters={filters} />
            ))}
          </ul>
        )}
        <Pagination meta={data?.orders.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="resi" />
      </Card>
    </div>
  );
}
