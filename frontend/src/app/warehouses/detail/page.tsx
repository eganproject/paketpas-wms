"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { ProductThumb, Sku } from "@/components/domain/product";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface WarehouseProduct {
  id: number;
  sku: string;
  name: string;
  unit: string;
  image_url?: string | null;
  stock: number;
  warehouse_stock: number;
  warehouse_damaged_stock: number;
}

interface WarehouseShow {
  warehouse: { id: number; code: string; name: string; address: string | null; is_default: boolean; is_active: boolean };
  products: Paginated<WarehouseProduct>;
}

/** Saldo barang di satu gudang (WarehouseController::show). */
export default function WarehouseDetailPage() {
  const { query, get, update, id } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<WarehouseShow>(id ? `/admin/warehouses/${id}` : null, query);
  const w = data?.warehouse;

  const columns: Column<WarehouseProduct>[] = [
    {
      key: "product",
      header: "Barang",
      primary: true,
      cell: (p) => (
        <div className="flex min-w-0 items-center gap-3">
          <ProductThumb url={p.image_url} name={p.name} />
          <div className="min-w-0">
            <Link href={`/products/detail?id=${p.id}`} className="block truncate font-medium text-ink underline-offset-4 hover:underline">
              {p.name}
            </Link>
            <Sku value={p.sku} />
          </div>
        </div>
      ),
    },
    {
      key: "here",
      header: "Stok di gudang ini",
      align: "right",
      mobileLabel: "Di gudang ini",
      cell: (p) => (
        <span className="tabular">
          <span className="font-semibold text-ink">{formatNumber(p.warehouse_stock)}</span> <span className="text-[11px] text-stone-400">{p.unit}</span>
          {p.warehouse_damaged_stock > 0 ? <span className="block text-[11px] text-red-600">{formatNumber(p.warehouse_damaged_stock)} rusak</span> : null}
        </span>
      ),
    },
    { key: "total", header: "Total semua gudang", align: "right", hideOnMobile: true, cell: (p) => <span className="tabular text-stone-600">{formatNumber(p.stock)}</span> },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/warehouses" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Gudang
          </Link>
        }
        title={
          <span className="flex flex-wrap items-center gap-2">
            {w?.name ?? "Gudang"}
            {w?.is_default ? <Badge tone="info">Default</Badge> : null}
            {w && !w.is_active ? <Badge tone="danger">Nonaktif</Badge> : null}
          </span>
        }
        summary={w ? [w.code, w.address].filter(Boolean).join(" · ") : undefined}
        actions={
          w ? (
            <Can ability="transfers.create">
              <Button asChild variant="secondary">
                <Link href={`/transfers/create?from=${w.id}`}>
                  <Icons.truck /> Pindah stok dari sini
                </Link>
              </Button>
            </Can>
          ) : null
        }
      />
      <Card className="overflow-hidden">
        <div className="border-b border-line p-3 sm:p-4">
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama, SKU, atau barcode..." className="min-w-0 flex-1" />
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={data?.products.data ?? []}
            columns={columns}
            rowKey={(p) => p.id}
            loading={isLoading || (isFetching && !data)}
            caption="Stok barang di gudang ini"
            empty={<EmptyState icon={Icons.package} title="Belum ada barang di gudang ini" description="Catat Barang Masuk ke gudang ini atau pindahkan stok dari gudang lain." />}
          />
        )}
        <Pagination meta={data?.products.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="barang" />
      </Card>
    </div>
  );
}
