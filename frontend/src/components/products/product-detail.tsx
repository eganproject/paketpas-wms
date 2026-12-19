"use client";

import { useMeasureUnits } from "@/components/domain/measure";
import { cbmOf, volumetricKg } from "@/lib/measure";
import { LotBadge } from "@/components/lots/lot-badge";
import Link from "next/link";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { ProductThumb, Sku, StockStatusBadge, type ProductRow } from "@/components/domain/product";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader, DescriptionList } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { Pagination } from "@/components/ui/pagination";
import { Tabs } from "@/components/ui/tabs";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDate, formatNumber, formatRupiah, formatTime } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { Paginated } from "@/lib/types";

export interface MovementRow {
  id: number;
  type: "in" | "out" | string;
  quantity: number;
  balance_after: number;
  description: string | null;
  created_at: string;
  is_incoming: boolean;
  is_damaged: boolean;
  bucket_label: string;
  source_label: string;
  source_url: string | null;
  user?: { id: number; name: string } | null;
}

interface BundleItem {
  id: number;
  component_id: number;
  quantity: number;
  component: ProductRow | null;
}

interface UsageItem {
  id: number;
  bundle_id: number;
  quantity: number;
  bundle: ProductRow | null;
}

export interface ProductShow {
  product: ProductRow & {
    bundle_components: BundleItem[];
    part_of_bundles: UsageItem[];
    group: (NonNullable<ProductRow["group"]> & { variants?: ProductRow[] }) | null;
  };
  movements: Paginated<MovementRow> | null;
  committed: Record<string, number>;
  /** Saldo per gudang (kosong bila modul Multi Gudang tertutup). */
  warehouse_stocks?: Array<{ id: number; name: string; is_default: boolean; stock: number; damaged_stock: number }>;
  /** Saldo per lokasi rak (kosong bila modul Lokasi Rak tertutup). */
  location_stocks?: Array<{ warehouse_id: number; location_id: number; code: string; zone: string | null; is_active: boolean; stock: number; damaged_stock: number }>;
  /** Saldo per batch, urut menurut metode keluar (modul Batch & Kedaluwarsa). */
  lot_stocks?: import("@/components/lots/types").LotRow[];
}

/** Berapa paket yang bisa dirakit dari satu komponen (sama dengan ProductBundleItem::availableSets). */
export function availableSets(item: BundleItem, committed: number): number {
  if (item.quantity < 1 || !item.component || !item.component.is_active) return 0;
  return Math.floor(Math.max(0, item.component.stock - committed) / item.quantity);
}

/**
 * Isi detail barang/paket: dipakai di panel kanan daftar barang dan di
 * halaman penuh /products/detail?id=.
 */
export function ProductDetail({ id, variant = "sheet" }: { id: string | number; variant?: "sheet" | "page" }) {
  const [page, setPage] = useState(1);
  const { data, isLoading, error, refetch } = useAdminPage<ProductShow>(`/admin/products/${id}`, page > 1 ? { page } : undefined);
  const { can } = useSession();
  const units = useMeasureUnits();
  /** "250 g · 10 × 10 × 15 cm · 0,0015 m³" atau "Belum diisi". */
  const measureText = (grams?: number | null, l?: number | null, w?: number | null, h?: number | null) => {
    const cbm = cbmOf(l, w, h);
    const parts = [
      grams ? units.w(grams / 1000) : null,
      cbm !== null ? `${l} × ${w} × ${h} cm` : null,
      cbm !== null ? units.v(cbm) : null,
      cbm !== null ? `volumetrik ${units.w(volumetricKg(cbm, units.divisor))}` : null,
    ].filter(Boolean);
    return parts.length ? parts.join(" · ") : <span className="text-stone-400">Belum diisi</span>;
  };

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-4" aria-busy="true">
        <Skeleton className="h-24 w-full" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }

  const { product, movements, committed } = data;
  const isBundle = product.is_bundle;
  const available = product.available_stock ?? product.stock;

  const summary = (
    <div className={variant === "page" ? "grid gap-4 lg:grid-cols-3" : "space-y-4"}>
      <Card className="p-4">
        <div className="flex items-start gap-4">
          <ProductThumb url={product.image_url} name={product.name} size="lg" />
          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-2">
              <Sku value={product.sku} />
              {isBundle ? <Badge tone="dark">Paket</Badge> : null}
              {product.is_variant ? <Badge tone="purple">Varian</Badge> : null}
              {!product.is_active ? <Badge tone="danger">Nonaktif</Badge> : null}
            </div>
            <p className="mt-3 text-xs text-stone-500">{isBundle ? "Masih bisa dijanjikan" : "Stok saat ini"}</p>
            <p className="text-3xl font-semibold tracking-tight tabular text-ink">
              {formatNumber(available)} <span className="text-base font-normal text-stone-500">{product.unit}</span>
            </p>
            <div className="mt-2 flex flex-wrap items-center gap-2 text-xs text-stone-500">
              <StockStatusBadge status={product.stock_status} />
              <span>{isBundle ? "dari stok komponen, dikurangi pesanan berjalan" : `batas minimum ${formatNumber(product.min_stock)} ${product.unit}`}</span>
            </div>
            {!isBundle && (product.damaged_stock ?? 0) > 0 ? (
              <Badge tone="danger" className="mt-2">
                {formatNumber(product.damaged_stock)} {product.unit} karantina
              </Badge>
            ) : null}
            {!isBundle && (data.warehouse_stocks?.length ?? 0) > 1 ? (
              <ul className="mt-3 space-y-1 border-t border-line pt-3 text-xs" aria-label="Stok per gudang">
                {data.warehouse_stocks!.map((w) => (
                  <li key={w.id} className="flex items-center justify-between gap-3">
                    <span className="flex items-center gap-1.5 text-stone-600">
                      <Icons.warehouse className="size-3.5 text-stone-400" aria-hidden="true" />
                      {w.name}
                    </span>
                    <span className="tabular font-medium text-ink">
                      {formatNumber(w.stock)}
                      {w.damaged_stock > 0 ? <span className="ml-1 text-red-600">+{formatNumber(w.damaged_stock)} rusak</span> : null}
                    </span>
                  </li>
                ))}
              </ul>
            ) : null}
            {!isBundle && (data.location_stocks?.length ?? 0) > 0 ? (
              <div className="mt-3 border-t border-line pt-3">
                <p className="mb-1.5 text-xs text-stone-500">Lokasi rak</p>
                <ul className="flex flex-wrap gap-1.5" aria-label="Stok per lokasi rak">
                  {data.location_stocks!.map((l) => (
                    <li key={l.location_id}>
                      <Link
                        href={`/locations/detail?id=${l.location_id}`}
                        className="inline-flex items-center gap-1 rounded-md bg-stone-50 px-2 py-1 text-xs ring-1 ring-inset ring-line hover:bg-stone-100"
                        title={(data.warehouse_stocks?.length ?? 0) > 1 ? data.warehouse_stocks!.find((w) => w.id === l.warehouse_id)?.name : undefined}
                      >
                        <Icons.mapPin className="size-3 text-stone-400" aria-hidden="true" />
                        <span className="font-mono font-medium text-ink">{l.code}</span>
                        <span className="tabular text-stone-600">{formatNumber(l.stock)}</span>
                        {l.damaged_stock > 0 ? <span className="tabular text-red-600">+{formatNumber(l.damaged_stock)}</span> : null}
                      </Link>
                    </li>
                  ))}
                </ul>
              </div>
            ) : null}
            {!isBundle && (data.lot_stocks?.length ?? 0) > 0 ? (
              <div className="mt-3 border-t border-line pt-3">
                <p className="mb-1.5 flex items-center justify-between text-xs text-stone-500">
                  <span>Batch (urutan keluar)</span>
                  <Link href={`/lots?search=${encodeURIComponent(product.sku)}`} className="underline-offset-2 hover:underline">
                    Semua batch
                  </Link>
                </p>
                <ul className="flex flex-wrap gap-1.5" aria-label="Stok per batch">
                  {data.lot_stocks!.slice(0, 12).map((l) => (
                    <li key={l.id} className="inline-flex items-center gap-1">
                      <LotBadge code={l.lot_code} expiry={l.expiry_date} status={l.expiry_status} href={`/lots/detail?id=${l.id}`} />
                      <span className="tabular text-xs text-stone-600">{formatNumber(l.stock)}</span>
                      {l.damaged_stock > 0 ? <span className="tabular text-xs text-red-600">+{formatNumber(l.damaged_stock)}</span> : null}
                    </li>
                  ))}
                </ul>
              </div>
            ) : null}
          </div>
        </div>
      </Card>

      <Card className="p-4">
        <DescriptionList
          items={[
            { label: "Kategori", value: product.category || "—" },
            { label: "Satuan", value: product.unit },
            { label: "Lokasi rak", value: product.location || "—", hidden: isBundle },
            { label: "Barcode", value: product.barcode || "—", hidden: isBundle },
            { label: "Isi paket", value: `${product.bundle_components.length} barang`, hidden: !isBundle },
            { label: `Berat & ukuran per ${isBundle ? "paket" : product.unit}`, value: measureText(product.weight_grams, product.length_cm, product.width_cm, product.height_cm) },
            {
              label: `Per koli (isi ${product.units_per_carton ?? 0} ${product.unit})`,
              value: measureText(product.carton_weight_grams, product.carton_length_cm, product.carton_width_cm, product.carton_height_cm) ,
              hidden: isBundle || !product.units_per_carton,
            },
            { label: "Harga pokok", value: formatRupiah(product.cost), hidden: product.cost === undefined || product.cost === null },
            {
              label: "Status",
              value: <Badge tone={product.is_active ? "success" : "danger"}>{product.is_active ? "Aktif" : "Nonaktif"}</Badge>,
            },
          ]}
        />
      </Card>

      {product.is_variant && product.group ? (
        <Card>
          <CardHeader
            title="Varian produk"
            description={product.group.name}
            action={
              <Button asChild variant="ghost" size="sm">
                <Link href={linkHref(`/admin/products/variants/${product.group.id}`)}>
                  <Icons.layers /> Lihat produk
                </Link>
              </Button>
            }
          />
          <ul className="divide-y divide-line px-4 pb-2">
            {(product.group.variants ?? []).map((sibling) => (
              <li key={sibling.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                <Link href={linkHref(`/admin/products/${sibling.id}`)} className={sibling.id === product.id ? "font-semibold text-ink" : "text-stone-700 hover:underline"}>
                  {sibling.variant_label || sibling.name}
                  <span className="block font-mono text-[11px] text-stone-400">{sibling.sku}</span>
                </Link>
                <span className="text-xs text-stone-500 tabular">
                  {formatNumber(sibling.stock)} {sibling.unit}
                </span>
              </li>
            ))}
          </ul>
        </Card>
      ) : null}

      {!isBundle && product.part_of_bundles.length ? (
        <Card>
          <CardHeader title="Dipakai di paket" description="Stok barang ini juga menentukan ketersediaan paket berikut." />
          <ul className="divide-y divide-line px-4 pb-2">
            {product.part_of_bundles.map((usage) =>
              usage.bundle ? (
                <li key={usage.id} className="flex items-center justify-between gap-3 py-2 text-sm">
                  <Link href={linkHref(`/admin/products/${usage.bundle.id}`)} className="min-w-0 truncate font-medium text-ink hover:underline">
                    {usage.bundle.name}
                    <span className="block font-mono text-[11px] text-stone-400">{usage.bundle.sku}</span>
                  </Link>
                  <span className="shrink-0 text-xs text-stone-500">
                    {usage.quantity} {product.unit} / paket
                  </span>
                </li>
              ) : null,
            )}
          </ul>
        </Card>
      ) : null}
    </div>
  );

  const bundleColumns: Column<BundleItem>[] = [
    {
      key: "item",
      header: "Barang",
      primary: true,
      cell: (item) => (
        <div className="min-w-0">
          {item.component ? (
            <Link href={linkHref(`/admin/products/${item.component.id}`)} className="font-medium text-ink hover:underline">
              {item.component.name}
            </Link>
          ) : (
            "—"
          )}
          <span className="block font-mono text-[11px] text-stone-400">{item.component?.sku}</span>
          {item.component && !item.component.is_active ? <span className="text-[11px] font-medium text-red-600">Nonaktif, paket tidak bisa dirakit</span> : null}
        </div>
      ),
    },
    { key: "qty", header: "Per paket", align: "right", cell: (item) => `${item.quantity} ${item.component?.unit ?? ""}` },
    { key: "stock", header: "Stok", align: "right", cell: (item) => formatNumber(item.component?.stock) },
    {
      key: "committed",
      header: "Dijanjikan",
      align: "right",
      cell: (item) => {
        const reserved = committed[item.component_id] ?? 0;
        return reserved > 0 ? <span className="text-amber-700">−{formatNumber(reserved)}</span> : <span className="text-stone-300">—</span>;
      },
    },
    {
      key: "sets",
      header: "Cukup untuk",
      align: "right",
      cell: (item) => {
        const sets = availableSets(item, committed[item.component_id] ?? 0);
        return <Badge tone={sets === available ? "warning" : "neutral"}>{formatNumber(sets)} paket</Badge>;
      },
    },
  ];

  const movementColumns: Column<MovementRow>[] = [
    {
      key: "date",
      header: "Tanggal",
      primary: true,
      cell: (m) => (
        <div>
          <p className="text-ink">{formatDate(m.created_at)}</p>
          <p className="text-[11px] text-stone-400">{formatTime(m.created_at)}</p>
        </div>
      ),
    },
    {
      key: "desc",
      header: "Keterangan",
      cell: (m) => (
        <div className="min-w-0">
          {m.source_url ? (
            <Link href={linkHref(m.source_url)} className="font-medium text-ink hover:underline">
              {m.source_label}
            </Link>
          ) : (
            <span className="font-medium text-ink">{m.source_label}</span>
          )}
          <p className="line-clamp-2 text-xs text-stone-500">{m.description}</p>
          {m.is_damaged ? <Badge tone="danger" className="mt-1">Karantina</Badge> : null}
        </div>
      ),
    },
    {
      key: "qty",
      header: "Masuk / keluar",
      align: "right",
      cell: (m) => (
        <span className={m.is_incoming ? "font-semibold text-emerald-600" : "font-semibold text-red-600"}>
          {m.is_incoming ? "+" : "−"}
          {formatNumber(m.quantity)}
        </span>
      ),
    },
    { key: "balance", header: "Saldo", align: "right", cell: (m) => <span className="font-medium tabular">{formatNumber(m.balance_after)}</span> },
    { key: "user", header: "Oleh", hideOnMobile: true, cell: (m) => <span className="text-stone-500">{m.user?.name ?? "Sistem"}</span> },
  ];

  const bundleTab = (
    <Card className="overflow-hidden">
      {product.bundle_components.length === 0 ? (
        <EmptyState
          title="Paket belum ada isinya"
          description="Selama isinya kosong, paket ini tidak bisa dipesan maupun dikirim."
          action={
            can("products.update") ? (
              <Button asChild>
                <Link href={linkHref(`/admin/products/${product.id}/edit`)}>
                  <Icons.plus /> Susun isi paket
                </Link>
              </Button>
            ) : null
          }
        />
      ) : (
        <>
          <DataTable rows={product.bundle_components} columns={bundleColumns} rowKey={(r) => r.id} caption="Isi paket" />
          <p className="flex gap-2 border-t border-line bg-stone-50/60 px-4 py-3 text-xs text-stone-600">
            <Icons.info className="mt-0.5 size-4 shrink-0 text-stone-400" />
            Paket tidak punya saldo sendiri. Angka {formatNumber(available)} adalah komponen yang paling sedikit menyediakan paket.
          </p>
        </>
      )}
    </Card>
  );

  const movementTab = movements ? (
    <Card className="overflow-hidden">
      <DataTable
        rows={movements.data}
        columns={movementColumns}
        rowKey={(r) => r.id}
        caption="Kartu stok"
        dense
        empty={<EmptyState title="Belum ada mutasi" description="Barang masuk, keluar, retur dan penyesuaian akan tercatat di sini." />}
      />
      <Pagination meta={movements.meta} onPageChange={setPage} label="mutasi" />
    </Card>
  ) : null;

  const actions = (
    <div className="flex flex-wrap gap-2">
      <Can ability="products.update">
        <Button asChild size="sm">
          <Link href={linkHref(`/admin/products/${product.id}/edit`)}>
            <Icons.pencil /> {isBundle ? "Ubah paket" : "Ubah barang"}
          </Link>
        </Button>
      </Can>
      <Button asChild variant="secondary" size="sm">
        <Link href={`/products/labels?ids[]=${product.id}`}>
          <Icons.qr /> Cetak QR
        </Link>
      </Button>
      {!isBundle ? (
        <Can ability="movements.view">
          <Button asChild variant="secondary" size="sm">
            <Link href={`/movements?product_id=${product.id}&range=semua`}>
              <Icons.chart /> Mutasi stok
            </Link>
          </Button>
        </Can>
      ) : null}
    </div>
  );

  if (variant === "page") {
    return (
      <div className="space-y-5">
        {actions}
        {summary}
        <section className="space-y-3">
          <h2 className="text-[15px] font-semibold text-ink">{isBundle ? "Isi paket" : "Kartu stok"}</h2>
          {isBundle ? bundleTab : movementTab}
        </section>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      {actions}
      <Tabs
        tabs={[
          { value: "ringkasan", label: "Ringkasan", content: summary },
          { value: "kartu", label: "Kartu stok", content: movementTab, hidden: isBundle },
          { value: "isi", label: "Isi paket", content: bundleTab, hidden: !isBundle },
        ]}
      />
    </div>
  );
}
