"use client";

import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { ListingMapForm, type ListingRow } from "@/components/channels/listing-map-form";
import { AccountSelect, MarketplaceMark, type ChannelAccountRow } from "@/components/channels/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, DescriptionList } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader, Section } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber, formatRupiah } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface ListingsIndex {
  listings: Paginated<ListingRow>;
  accounts: ChannelAccountRow[];
  stats: { total: number; unmapped: number; manual: number };
}

const FILTER_KEYS = ["search", "account", "status"] as const;

function MatchBadge({ listing }: { listing: ListingRow }) {
  if (!listing.product) return <Badge tone="warning">Belum dipetakan</Badge>;
  return <Badge tone={listing.match_type === "manual" ? "purple" : "success"}>{listing.match_type === "manual" ? "Manual" : "Otomatis"}</Badge>;
}

function ListingTitle({ listing }: { listing: ListingRow }) {
  return (
    <div className="min-w-0">
      <p className="font-medium text-ink">{listing.title || "Tanpa nama"}</p>
      <p className="text-xs text-stone-500">
        {listing.variant_name ? `${listing.variant_name} · ` : null}
        {listing.account?.name}
        {listing.removed_at ? <span className="text-red-700"> · hilang dari toko</span> : null}
      </p>
    </div>
  );
}

function ListingDetail({ listing, canMap }: { listing: ListingRow; canMap: boolean }) {
  return (
    <div className="space-y-5 pt-4">
      <div className="flex flex-wrap items-center gap-2">
        <MarketplaceMark channel={listing.account?.channel} marketplace={listing.account?.marketplace} />
        <span className="text-sm text-stone-600">{listing.account?.name}</span>
        <MatchBadge listing={listing} />
        {listing.removed_at ? <Badge tone="danger">Hilang dari toko</Badge> : null}
      </div>

      <Section title="Pasangan SKU">
        {listing.product ? (
          <Card className="p-4">
            <div className="flex flex-wrap items-center gap-2">
              <Sku value={listing.product.sku} />
              <MatchBadge listing={listing} />
            </div>
            <p className="mt-1 text-sm text-ink">{listing.product.name}</p>
            <p className="mt-1 text-xs text-stone-500">
              {listing.match_type === "manual"
                ? "Dipasangkan manual: tidak diubah oleh tarikan katalog berikutnya."
                : "Cocok otomatis lewat kode SKU yang sama persis."}
            </p>
          </Card>
        ) : (
          <p className="text-sm text-stone-500">Belum terpasang. Stok listing ini tidak dikirim sampai dipasangkan ke SKU internal.</p>
        )}
        {canMap ? <ListingMapForm key={`${listing.id}-${listing.match_type}-${listing.product_id}`} listing={listing} /> : null}
      </Section>

      <Section title="Data dari toko">
        <Card className="p-4">
          <DescriptionList
            items={[
              { label: "SKU toko", value: listing.external_sku ? <span className="font-mono">{listing.external_sku}</span> : "kosong" },
              { label: "ID produk", value: <span className="font-mono">{listing.external_product_id}</span> },
              { label: "ID varian", value: listing.external_variant_id ? <span className="font-mono">{listing.external_variant_id}</span> : "—" },
              { label: "Status di toko", value: listing.channel_status || "—" },
              { label: "Harga di toko", value: listing.channel_price !== null ? formatRupiah(listing.channel_price) : "—" },
              { label: "Stok di toko", value: listing.channel_stock ?? "—" },
              { label: "Stok terakhir dikirim", value: listing.stock_pushed !== null && listing.stock_pushed !== undefined ? `${formatNumber(listing.stock_pushed)} · ${formatDateTime(listing.stock_pushed_at)}` : "—" },
              { label: "Terakhir terlihat", value: formatDateTime(listing.last_seen_at, "—") },
            ]}
          />
          {listing.stock_push_error ? <p className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">{listing.stock_push_error}</p> : null}
        </Card>
      </Section>
    </div>
  );
}

export default function ChannelListingsPage() {
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<ListingsIndex>("/admin/channels/listings", query);
  const autoMatch = useAdminAction({ followRedirect: false });

  const listings = data?.listings.data ?? [];
  const stats = data?.stats;
  const filtered = FILTER_KEYS.some((key) => get(key));
  const canMap = can("channels.map");
  const openRow = listings.find((l) => String(l.id) === open);
  const statHref = (status: string) => `/channels/listings?${new URLSearchParams({ ...(get("account") ? { account: get("account") } : {}), status }).toString()}`;

  const columns: Column<ListingRow>[] = [
    { key: "title", header: "Produk di toko", primary: true, cell: (l) => <ListingTitle listing={l} /> },
    {
      key: "external_sku",
      header: "SKU toko",
      cell: (l) => (l.external_sku ? <span className="rounded border border-line px-1.5 py-0.5 font-mono text-[11px] text-stone-600">{l.external_sku}</span> : <span className="text-xs text-stone-400">kosong</span>),
    },
    {
      key: "product",
      header: "SKU internal",
      cell: (l) =>
        l.product ? (
          <div className="min-w-0">
            <div className="flex flex-wrap items-center gap-1">
              <Sku value={l.product.sku} />
              <MatchBadge listing={l} />
            </div>
            <p className="mt-0.5 truncate text-xs text-stone-500">{l.product.name}</p>
          </div>
        ) : (
          <MatchBadge listing={l} />
        ),
    },
    { key: "stock", header: "Stok toko", align: "right", cell: (l) => <span className="tabular">{l.channel_stock ?? "—"}</span> },
    ...(canMap
      ? [
          {
            key: "map",
            header: <span className="block text-right">Pasangkan</span>,
            hideOnMobile: true,
            cell: (l: ListingRow) => (
              <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
                <ListingMapForm key={`${l.id}-${l.match_type}-${l.product_id}`} listing={l} compact />
              </div>
            ),
          } satisfies Column<ListingRow>,
        ]
      : []),
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pemetaan SKU"
        summary="Pasangkan produk/varian di toko ke SKU internal. Hanya listing yang terpasang yang dikirim stoknya."
        actions={
          <Can ability="channels.map">
            <Button
              variant="secondary"
              loading={autoMatch.isPending}
              onClick={() => autoMatch.mutate({ method: "POST", path: "/admin/channels/listings/auto-match", body: get("account") ? { account: get("account") } : {} })}
            >
              <Icons.refresh /> Cocokkan otomatis lewat SKU
            </Button>
          </Can>
        }
      />

      <StatGrid className="lg:grid-cols-3">
        <StatCard label="Listing aktif" value={stats ? formatNumber(stats.total) : "…"} icon={<Icons.tag />} />
        <StatCard
          label="Belum dipetakan"
          value={stats ? formatNumber(stats.unmapped) : "…"}
          tone={stats?.unmapped ? "warning" : "neutral"}
          href={statHref("unmapped")}
          icon={<Icons.warning />}
        />
        <StatCard label="Dipasangkan manual" value={stats ? formatNumber(stats.manual) : "…"} href={statHref("manual")} icon={<Icons.pencil />} />
      </StatGrid>

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status pemetaan"
            value={get("status")}
            onChange={(status) => update({ status })}
            chips={[
              { value: "", label: "Semua listing" },
              { value: "unmapped", label: "Belum dipetakan", count: stats?.unmapped },
              { value: "mapped", label: "Sudah dipetakan" },
              { value: "auto", label: "Cocok otomatis" },
              { value: "manual", label: "Manual", count: stats?.manual },
              { value: "removed", label: "Hilang dari toko" },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama produk, varian, atau SKU" className="min-w-0 flex-1" />
            <AccountSelect accounts={data?.accounts ?? []} value={get("account")} onChange={(account) => update({ account })} />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, account: null, status: null })}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={listings}
            columns={columns}
            rowKey={(l) => l.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(l) => update({ buka: l.id }, { resetPage: false, replace: false })}
            activeKey={open ? Number(open) : null}
            caption="Daftar listing marketplace"
            empty={<EmptyState icon={Icons.tag} title="Tidak ada listing" description="Listing muncul setelah katalog toko ditarik. Ubah filter bila sedang menyaring." />}
          />
        )}
        <Pagination meta={data?.listings.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="listing" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? update({ buka: null }, { resetPage: false, replace: false }) : undefined)}
        title={openRow ? openRow.title || "Tanpa nama" : "Listing"}
        description={openRow?.variant_name ?? undefined}
        breadcrumb={
          <>
            Pemetaan SKU <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.external_sku ?? `#${open}`}</span>
          </>
        }
      >
        {openRow ? (
          <ListingDetail listing={openRow} canMap={canMap} />
        ) : (
          <EmptyState title="Listing tidak ada di halaman ini" description="Tutup panel lalu pilih listing dari daftar." />
        )}
      </Sheet>
    </div>
  );
}
