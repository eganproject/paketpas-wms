"use client";

import { CapacityDetail } from "@/components/locations/capacity";
import Link from "next/link";
import { useState } from "react";
import { ProductThumb, Sku } from "@/components/domain/product";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { LocationLabelMenu } from "@/components/locations/label-menu";
import { LocationModal } from "@/components/locations/location-forms";
import type { LocationContent, LocationShow } from "@/components/locations/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import { useRouter } from "next/navigation";

/** Isi satu lokasi rak dan riwayat keluar-masuknya (LocationController::show). */
export default function LocationDetailPage() {
  const router = useRouter();
  const { query, get, update, id } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<LocationShow>(id ? `/admin/locations/${id}` : null, query);
  const [editing, setEditing] = useState(false);
  const location = data?.location;

  const columns: Column<LocationContent>[] = [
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
            {row.product ? <Sku value={row.product.sku} /> : null}
          </div>
        </div>
      ),
    },
    {
      key: "stock",
      header: "Layak jual",
      align: "right",
      mobileLabel: "Layak jual",
      cell: (row) => (
        <span className="tabular">
          <span className="font-semibold text-ink">{formatNumber(row.stock)}</span> <span className="text-[11px] text-stone-400">{row.product?.unit}</span>
        </span>
      ),
    },
    {
      key: "damaged",
      header: "Karantina",
      align: "right",
      hideOnMobile: true,
      cell: (row) => <span className={row.damaged_stock > 0 ? "tabular text-red-600" : "tabular text-stone-400"}>{formatNumber(row.damaged_stock)}</span>,
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (row) =>
        location && row.stock > 0 ? (
          <Can ability="location-moves.create">
            <Button asChild variant="ghost" size="sm" className="text-xs">
              <Link href={`/location-moves/create?warehouse=${location.warehouse_id}&from=${location.id}&product=${row.product_id}`}>
                <Icons.move /> Pindah
              </Link>
            </Button>
          </Can>
        ) : null,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/locations" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Lokasi Rak
          </Link>
        }
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono">{location?.code ?? "Lokasi"}</span>
            {location && !location.is_active ? <Badge tone="danger">Nonaktif</Badge> : null}
            {location ? <Badge tone="neutral">{location.type_label}</Badge> : null}
          </span>
        }
        summary={location ? [location.warehouse?.name, location.zone ? `Zona ${location.zone}` : null, location.name].filter(Boolean).join(" · ") : undefined}
        actions={
          location ? (
            <>
              <LocationLabelMenu query={{ ids: [location.id] }} label="Cetak Label" />
              <Can ability="location-moves.create">
                <Button asChild variant="secondary">
                  <Link href={`/location-moves/create?warehouse=${location.warehouse_id}&to=${location.id}`}>
                    <Icons.packageOpen /> Putaway ke sini
                  </Link>
                </Button>
              </Can>
              <Can ability="locations.manage">
                <Button variant="ghost" onClick={() => setEditing(true)}>
                  <Icons.pencil /> Ubah
                </Button>
              </Can>
            </>
          ) : null
        }
      />

      <StatGrid>
        <StatCard label="SKU di lokasi ini" value={data ? formatNumber(data.totals.skus) : "…"} icon={<Icons.package />} />
        <StatCard label="Unit layak jual" value={data ? formatNumber(data.totals.units) : "…"} icon={<Icons.boxes />} />
        <StatCard label="Unit karantina" tone={data && data.totals.damaged > 0 ? "danger" : "neutral"} value={data ? formatNumber(data.totals.damaged) : "…"} icon={<Icons.warning />} />
      </StatGrid>

      {data?.capacity && data.capacity.percent !== null ? (
        <Card className="p-4">
          <p className="mb-2 text-[13px] font-semibold text-ink">Kapasitas rak</p>
          <CapacityDetail capacity={data.capacity} />
        </Card>
      ) : null}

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
            rows={data?.contents.data ?? []}
            columns={columns}
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            caption="Isi lokasi"
            empty={<EmptyState icon={Icons.mapPin} title="Lokasi ini kosong" description="Barang masuk ke sini lewat Barang Masuk (kolom Simpan di rak) atau Putaway." />}
          />
        )}
        <Pagination meta={data?.contents.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="barang" />
      </Card>

      <Card className="overflow-hidden">
        <CardHeader title="Riwayat Lokasi" description="50 perubahan terakhir di lokasi ini." />
        {data && data.movements.length === 0 ? (
          <EmptyState icon={Icons.history} title="Belum ada riwayat" description="Setiap barang yang masuk atau keluar dari lokasi ini tercatat di sini." />
        ) : (
          <ul className="divide-y divide-line">
            {(data?.movements ?? []).map((m) => (
              <li key={m.id} className="flex items-start justify-between gap-3 px-4 py-3 sm:px-5">
                <div className="min-w-0">
                  <p className="truncate text-sm text-ink">
                    {m.product?.name ?? "Barang"} <span className="font-mono text-[11px] text-stone-500">{m.product?.sku}</span>
                    {m.bucket === "damaged" ? <Badge tone="danger" className="ml-1.5">Karantina</Badge> : null}
                  </p>
                  <p className="mt-0.5 text-xs text-stone-500">
                    {m.reference_url ? (
                      <Link href={linkHref(m.reference_url)} className="font-mono underline-offset-2 hover:underline">
                        {m.reference_code}
                      </Link>
                    ) : null}
                    {m.reference_url ? " · " : null}
                    {m.description}
                    {m.user ? ` · ${m.user.name}` : ""} · {formatDateTime(m.created_at)}
                  </p>
                </div>
                <div className="shrink-0 text-right tabular">
                  <p className={m.quantity > 0 ? "text-sm font-semibold text-emerald-600" : "text-sm font-semibold text-red-600"}>
                    {m.quantity > 0 ? "+" : ""}
                    {formatNumber(m.quantity)}
                  </p>
                  <p className="text-[11px] text-stone-400">sisa {formatNumber(m.balance_after)}</p>
                </div>
              </li>
            ))}
          </ul>
        )}
      </Card>

      {editing && location ? <LocationModal location={location} data={data} onClose={() => setEditing(false)} onDeleted={() => router.push("/locations")} /> : null}
    </div>
  );
}
