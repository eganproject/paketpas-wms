"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { ProductThumb, Sku, StockStatusBadge, type ProductRow } from "@/components/domain/product";
import { ProductDetail } from "@/components/products/product-detail";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Sparkline } from "@/components/ui/charts";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DropdownMenu } from "@/components/ui/dropdown";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface ProductsIndex {
  products: Paginated<ProductRow>;
  categories: string[];
  summary: { total: number; units: number; low: number; out: number; bundles: number };
  trends: Record<string, number[]>;
}

const FILTER_KEYS = ["search", "category", "stock", "status", "type"] as const;

/** Bar stok terhadap batas minimum: penuh = 3× batas minimum. */
function StockLevel({ product }: { product: ProductRow }) {
  if (product.is_bundle) return null;
  const max = Math.max(product.min_stock * 3, product.stock, 1);
  const pct = Math.min(100, Math.round((product.stock / max) * 100));
  const minPct = Math.min(100, Math.round((product.min_stock / max) * 100));
  const color = product.stock_status === "habis" ? "bg-red-500" : product.stock_status === "menipis" ? "bg-amber-500" : "bg-emerald-500";
  return (
    <div className="relative mt-1.5 h-1.5 w-28 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
      <div className={cn("h-full rounded-full", color)} style={{ width: `${pct}%` }} />
      {product.min_stock > 0 ? <div className="absolute inset-y-0 w-px bg-stone-400" style={{ left: `${minPct}%` }} /> : null}
    </div>
  );
}

export default function ProductsPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<ProductsIndex>("/admin/products", query);
  const action = useAdminAction({ followRedirect: false });

  const [selected, setSelected] = useState<Array<string | number>>([]);
  const [allFiltered, setAllFiltered] = useState(false);
  const [minStock, setMinStock] = useState("");

  const products = data?.products.data ?? [];
  const meta = data?.products.meta;
  const summary = data?.summary;
  const filtered = FILTER_KEYS.some((key) => get(key));
  const canBulk = can("products.update");

  const openProduct = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  const remove = async (product: ProductRow) => {
    const ok = await confirm({ title: "Hapus barang ini?", description: `${product.name} akan dihapus dari master data.`, confirmLabel: "Hapus", danger: true });
    if (!ok) return;
    action.mutate({ method: "DELETE", path: `/admin/products/${product.id}` }, { onSuccess: () => openProduct(null) });
  };

  const applyBulk = () => {
    const filters = Object.fromEntries(FILTER_KEYS.filter((k) => get(k)).map((k) => [k, get(k)]));
    action.mutate(
      {
        method: "PATCH",
        path: "/admin/products/bulk/min-stock",
        body: { min_stock: minStock, scope: allFiltered ? "filtered" : "selected", ids: allFiltered ? [] : selected, ...filters },
      },
      {
        onSuccess: () => {
          setSelected([]);
          setAllFiltered(false);
          setMinStock("");
        },
      },
    );
  };

  const columns: Column<ProductRow>[] = [
    {
      key: "name",
      header: "Barang",
      sortKey: "name",
      primary: true,
      cell: (p) => (
        <div className={cn("flex min-w-0 items-center gap-3", p.is_variant && "md:pl-4")}>
          <ProductThumb url={p.image_url} name={p.name} />
          <div className="min-w-0">
            <div className="flex flex-wrap items-center gap-1.5">
              <Sku value={p.sku} />
              {p.is_bundle ? <Badge tone="dark">Paket</Badge> : null}
              {p.is_variant ? <Badge tone="purple">{p.variant_label || "Varian"}</Badge> : null}
              {!p.is_active ? <Badge tone="danger">Nonaktif</Badge> : null}
            </div>
            <p className="mt-0.5 truncate font-medium text-ink">{p.name}</p>
            {p.barcode ? <p className="font-mono text-[11px] text-stone-400">Barcode {p.barcode}</p> : null}
          </div>
        </div>
      ),
    },
    { key: "category", header: "Kategori", sortKey: "category", hideOnMobile: true, cell: (p) => <span className="text-stone-600">{p.category || "—"}</span> },
    { key: "location", header: "Lokasi", sortKey: "location", cell: (p) => <span className="font-mono text-xs text-stone-500">{p.location || "—"}</span> },
    {
      key: "stock",
      header: "Stok",
      sortKey: "stock",
      cell: (p) => (
        <div>
          <p className="tabular">
            <span className="font-semibold text-ink">{formatNumber(p.available_stock ?? p.stock)}</span>{" "}
            <span className="text-xs text-stone-400">{p.unit}</span>
          </p>
          {p.is_bundle ? <p className="text-[11px] text-stone-400">bisa dijanjikan</p> : <StockLevel product={p} />}
          {!p.is_bundle ? <p className="mt-0.5 text-[11px] text-stone-400">min. {formatNumber(p.min_stock)}</p> : null}
        </div>
      ),
    },
    {
      key: "trend",
      header: "14 hari",
      hideOnMobile: true,
      cell: (p) => {
        const values = data?.trends[String(p.id)];
        return values ? <Sparkline values={values} label={`Saldo ${p.name} 14 hari terakhir`} /> : <span className="text-stone-300">—</span>;
      },
    },
    { key: "status", header: "Status", cell: (p) => <StockStatusBadge status={p.stock_status} /> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (p) => (
        <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <DropdownMenu
            trigger={
              <Button variant="ghost" size="icon-sm" aria-label={`Aksi untuk ${p.name}`}>
                <Icons.more />
              </Button>
            }
            items={[
              { label: "Buka kartu stok", icon: <Icons.eye />, onSelect: () => router.push(linkHref(`/admin/products/${p.id}`)) },
              { label: "Ubah", icon: <Icons.pencil />, onSelect: () => router.push(linkHref(`/admin/products/${p.id}/edit`)), hidden: !can("products.update") },
              { label: "Cetak QR", icon: <Icons.qr />, onSelect: () => router.push(`/products/labels?ids[]=${p.id}`) },
              {
                label: "Lihat produk induk",
                icon: <Icons.layers />,
                onSelect: () => router.push(linkHref(`/admin/products/variants/${p.product_group_id}`)),
                hidden: !p.is_variant,
              },
              { label: "Hapus", icon: <Icons.trash />, danger: true, separatorBefore: true, onSelect: () => remove(p), hidden: !can("products.delete") },
            ]}
          />
        </div>
      ),
    },
  ];

  const openRow = products.find((p) => String(p.id) === open);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Barang"
        summary={summary ? `${formatNumber(summary.total)} SKU · ${formatNumber(summary.units)} unit di gudang` : "Master data barang sekaligus saldo stoknya."}
        actions={
          <>
            <Can ability="products.import">
              <Button asChild variant="secondary">
                <Link href="/products/import">
                  <Icons.import /> Impor
                </Link>
              </Button>
            </Can>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/products/export", query)} download>
                <Icons.download /> Unduh Excel
              </a>
            </Button>
            <Button asChild variant="secondary" className="max-sm:hidden">
              <Link href="/products/labels">
                <Icons.qr /> Cetak QR
              </Link>
            </Button>
            <Can ability="products.create">
              <Button asChild>
                <Link href="/products/create">
                  <Icons.plus /> Tambah barang
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <StatGrid className={summary && summary.bundles > 0 ? "xl:grid-cols-5" : undefined}>
        <StatCard label="Jenis barang" value={summary ? formatNumber(summary.total) : "…"} hint="SKU barang di rak" icon={<Icons.package />} />
        <StatCard label="Total unit" value={summary ? formatNumber(summary.units) : "…"} hint="Seluruh stok tersedia" icon={<Icons.boxes />} />
        <StatCard label="Stok menipis" tone={summary?.low ? "warning" : "neutral"} value={summary ? formatNumber(summary.low) : "…"} hint="Di bawah batas minimum" icon={<Icons.warning />} />
        <StatCard label="Stok habis" tone={summary?.out ? "danger" : "neutral"} value={summary ? formatNumber(summary.out) : "…"} hint="Perlu segera diisi" icon={<Icons.packageX />} />
        {summary && summary.bundles > 0 ? <StatCard label="Paket bundling" value={formatNumber(summary.bundles)} hint="Dirakit dari isinya" icon={<Icons.layers />} /> : null}
      </StatGrid>

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status stok"
            value={get("stock")}
            onChange={(stock) => update({ stock })}
            chips={[
              { value: "", label: "Semua" },
              { value: "safe", label: "Aman" },
              { value: "low", label: "Menipis", count: summary?.low },
              { value: "out", label: "Habis", count: summary?.out },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama, SKU, atau barcode" className="min-w-0 flex-1" />
            <div className="grid grid-cols-2 gap-2 sm:flex">
              <Select
                aria-label="Kategori"
                value={get("category")}
                onChange={(e) => update({ category: e.target.value })}
                placeholder="Semua kategori"
                options={(data?.categories ?? []).map((c) => ({ value: c, label: c }))}
                className="sm:w-44"
              />
              <Select
                aria-label="Jenis barang"
                value={get("type")}
                onChange={(e) => update({ type: e.target.value })}
                placeholder="Semua jenis"
                options={[
                  { value: "single", label: "Barang" },
                  { value: "variant", label: "Bervarian" },
                  { value: "bundle", label: "Paket" },
                ]}
                className="sm:w-36"
              />
            </div>
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, category: null, stock: null, status: null, type: null })}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>

        {canBulk && (selected.length > 0 || allFiltered) ? (
          <div className="sticky top-14 z-10 flex flex-col gap-3 border-b border-brand-200 bg-brand-50 px-4 py-3 lg:top-0 lg:flex-row lg:items-center lg:justify-between">
            <div className="text-sm">
              <p className="font-semibold text-ink">{allFiltered ? `Seluruh ${formatNumber(meta?.total)} barang sesuai saringan dipilih` : `${selected.length} barang dipilih`}</p>
              <p className="text-xs text-stone-600">
                {!allFiltered && meta && (meta.total ?? 0) > products.length && selected.length === products.length ? (
                  <button type="button" className="mr-2 font-medium underline underline-offset-4" onClick={() => setAllFiltered(true)}>
                    Pilih seluruh {formatNumber(meta.total)} barang sesuai saringan
                  </button>
                ) : null}
                Hanya batas menipis yang diubah, stok tidak tersentuh.
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <label className="flex items-center gap-2 text-xs text-stone-600">
                Batas menipis
                <Input type="number" min={0} max={999999} inputMode="numeric" value={minStock} onChange={(e) => setMinStock(e.target.value)} className="h-9 w-24" />
              </label>
              {!allFiltered ? (
                <Button asChild variant="secondary" size="sm">
                  <Link href={`/products/labels?${selected.map((id) => `ids[]=${id}`).join("&")}`}>
                    <Icons.qr /> Cetak QR
                  </Link>
                </Button>
              ) : null}
              <Button size="sm" onClick={applyBulk} disabled={minStock === ""} loading={action.isPending}>
                <Icons.check /> Terapkan ke {allFiltered ? formatNumber(meta?.total) : selected.length} barang
              </Button>
              <Button
                variant="ghost"
                size="icon-sm"
                aria-label="Batalkan pilihan"
                onClick={() => {
                  setSelected([]);
                  setAllFiltered(false);
                }}
              >
                <Icons.close />
              </Button>
            </div>
          </div>
        ) : null}

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={products}
            columns={columns}
            rowKey={(p) => p.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(p) => openProduct(p.id)}
            activeKey={open ? Number(open) : null}
            selectable={canBulk}
            selected={selected}
            onSelectedChange={(keys) => {
              setSelected(keys);
              setAllFiltered(false);
            }}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar barang"
            empty={
              <EmptyState
                title={filtered ? "Barang tidak ditemukan" : "Belum ada barang"}
                description={filtered ? "Coba kata kunci atau saringan lain." : "Tambahkan barang satu per satu, atau impor banyak sekaligus dari Excel beserta stoknya."}
                action={
                  !filtered && can("products.create") ? (
                    <Button asChild>
                      <Link href="/products/create">
                        <Icons.plus /> Tambah barang
                      </Link>
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="barang" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? openProduct(null) : undefined)}
        title={openRow?.name ?? "Detail barang"}
        breadcrumb={
          <>
            Barang <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.sku ?? `#${open}`}</span>
          </>
        }
        onExpand={open ? () => router.push(linkHref(`/admin/products/${open}`)) : undefined}
      >
        {open ? <ProductDetail id={open} /> : null}
      </Sheet>
    </div>
  );
}
