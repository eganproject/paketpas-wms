"use client";

import Link from "next/link";
import { useState } from "react";
import { ProductThumb, Sku } from "@/components/domain/product";
import { hasManyWarehouses, warehouseFilterDef } from "@/components/domain/warehouse";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { LotModal } from "@/components/lots/lot-modal";
import { daysLabel, expiryTone, METHOD_SHORT, type LotRow, type LotsIndex } from "@/components/lots/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterBar } from "@/components/ui/filter-bar";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatNumber } from "@/lib/format";

/** Batch & tanggal kedaluwarsa per barang per gudang (LotController::index). */
export default function LotsPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<LotsIndex>("/admin/lots", query);
  const [editing, setEditing] = useState<LotRow | null>(null);
  const rows = data?.lots.data ?? [];
  const multi = hasManyWarehouses(data?.warehouses);
  const stats = data?.stats;
  const canManage = can("lots.manage");
  const canDispose = can("disposals.create");

  const columns: Column<LotRow>[] = [
    {
      key: "product",
      header: "Barang",
      primary: true,
      cell: (row) => (
        <div className="flex min-w-0 items-center gap-3">
          <ProductThumb url={row.product?.image_url} name={row.product?.name ?? ""} />
          <div className="min-w-0">
            {row.product ? (
              <Link href={`/products/detail?id=${row.product.id}`} className="block truncate font-medium text-ink underline-offset-4 hover:underline">
                {row.product.name}
              </Link>
            ) : (
              <span className="text-stone-500">Barang terhapus</span>
            )}
            <div className="flex flex-wrap items-center gap-1.5">
              {row.product ? <Sku value={row.product.sku} /> : null}
              {multi && row.warehouse ? <span className="text-[11px] text-stone-500">{row.warehouse.name}</span> : null}
            </div>
          </div>
        </div>
      ),
    },
    {
      key: "code",
      header: "Batch",
      sortKey: "code",
      mobileLabel: "Batch",
      cell: (row) => (
        <Link href={`/lots/detail?id=${row.id}`} className="font-mono text-sm font-semibold text-ink underline-offset-4 hover:underline">
          {row.lot_code}
        </Link>
      ),
    },
    {
      key: "expiry",
      header: "Kedaluwarsa",
      sortKey: "expiry",
      mobileLabel: "Kedaluwarsa",
      cell: (row) =>
        row.expiry_date ? (
          <div className="flex flex-col items-start gap-0.5">
            <span className="tabular text-sm text-ink">{formatDate(row.expiry_date)}</span>
            <Badge tone={expiryTone(row.expiry_status)}>
              {row.expiry_status_label}
              {row.expiry_status !== "ok" ? ` · ${daysLabel(row.days_to_expiry)}` : ""}
            </Badge>
          </div>
        ) : (
          <span className="text-xs text-stone-400">Tanpa tanggal</span>
        ),
    },
    { key: "received", header: "Masuk", sortKey: "received", hideOnMobile: true, cell: (row) => <span className="tabular text-xs text-stone-500">{formatDate(row.received_at)}</span> },
    {
      key: "stock",
      header: "Isi",
      sortKey: "stock",
      align: "right",
      mobileLabel: "Isi",
      cell: (row) => (
        <span className="tabular">
          <span className="font-semibold text-ink">{formatNumber(row.stock)}</span> <span className="text-[11px] text-stone-400">{row.product?.unit}</span>
          {row.damaged_stock ? <span className="block text-[11px] text-red-600">+{formatNumber(row.damaged_stock)} karantina</span> : null}
        </span>
      ),
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (row) => (
        <div className="flex justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          {canDispose && row.stock > 0 && row.expiry_status === "expired" ? (
            <Button asChild variant="ghost" size="sm" className="text-xs text-red-600 hover:bg-red-50">
              <Link href={`/disposals/create?bucket=good&action=ditandai_rusak&product=${row.product_id}&lot=${row.id}`} title="Pindahkan batch ini ke Stok Karantina">
                <Icons.warning /> Karantina
              </Link>
            </Button>
          ) : null}
          {canManage ? (
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah batch ${row.lot_code}`} title="Ubah kode / kedaluwarsa" onClick={() => setEditing(row)}>
              <Icons.pencil />
            </Button>
          ) : null}
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Batch & Kedaluwarsa"
        summary={
          data
            ? `Metode keluar ${METHOD_SHORT[data.method] ?? data.method.toUpperCase()}: ${data.method_label.split(": ")[1] ?? data.method_label}. HPP ${data.costing === "lot" ? "mengikuti batch yang keluar" : "rata-rata bergerak"}.`
            : "Kode batch dan tanggal kedaluwarsa tiap barang per gudang."
        }
        actions={
          <Can ability="lots.manage">
            <Button asChild variant="secondary">
              <Link href="/settings?modul=lots">
                <Icons.settings /> Atur Metode
              </Link>
            </Button>
          </Can>
        }
      />

      <StatGrid>
        <StatCard
          label="Sudah kedaluwarsa"
          tone={stats && stats.expired_lots > 0 ? "danger" : "neutral"}
          value={stats ? formatNumber(stats.expired_units) : "…"}
          hint={stats ? `${formatNumber(stats.expired_lots)} batch · unit layak jual` : undefined}
          href="/lots?status=expired"
          icon={<Icons.warning />}
        />
        <StatCard
          label={`Kedaluwarsa ≤ ${data?.near_days ?? 30} hari`}
          tone={stats && stats.near_lots > 0 ? "warning" : "neutral"}
          value={stats ? formatNumber(stats.near_units) : "…"}
          hint={stats ? `${formatNumber(stats.near_lots)} batch` : undefined}
          href="/lots?status=near"
          icon={<Icons.calendar />}
        />
        <StatCard label="Batch berisi" value={stats ? formatNumber(stats.lots) : "…"} icon={<Icons.tag />} />
      </StatGrid>

      <Card className="overflow-hidden">
        <FilterBar
          search="Cari kode batch, SKU, atau nama barang…"
          chips={{
            key: "status",
            label: "Status",
            chips: [
              { value: "expired", label: "Kedaluwarsa" },
              { value: "near", label: "Segera kedaluwarsa" },
              { value: "ok", label: "Aman" },
              { value: "none", label: "Tanpa tanggal" },
              { value: "empty", label: "Sudah habis" },
            ],
          }}
          filters={[warehouseFilterDef(data?.warehouses)]}
          actions={
            <Button asChild variant="ghost" size="sm">
              <a href={buildUrl("/admin/lots/export", query)} download>
                <Icons.download /> Excel
              </a>
            </Button>
          }
        />

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar batch"
            empty={
              <EmptyState
                icon={Icons.tag}
                title="Belum ada batch"
                description="Batch tercatat saat barang masuk (isi kode batch dan tanggal kedaluwarsa di tiap baris), dari penerimaan PO, hasil produksi, dan retur."
              />
            }
          />
        )}
        <Pagination meta={data?.lots.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="batch" />
      </Card>

      {editing ? <LotModal lot={editing} onClose={() => setEditing(null)} /> : null}
    </div>
  );
}
