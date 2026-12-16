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
import { Alert, EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader, Section } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { Tabs } from "@/components/ui/tabs";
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

function ListingsTab() {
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
      <Can ability="channels.map">
        <div className="flex justify-end">
          <Button
            variant="secondary"
            loading={autoMatch.isPending}
            onClick={() => autoMatch.mutate({ method: "POST", path: "/admin/channels/listings/auto-match", body: get("account") ? { account: get("account") } : {} })}
          >
            <Icons.refresh /> Cocokkan otomatis lewat SKU
          </Button>
        </div>
      </Can>

      <StatGrid className="lg:grid-cols-3">
        <StatCard label="Listing aktif" value={stats ? formatNumber(stats.total) : "…"} icon={<Icons.tag />} />
        <StatCard
          label="SKU toko belum ada di Paketpas"
          hint="Belum dipetakan ke SKU internal"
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

interface MissingAccount {
  id: number;
  name: string;
  channel?: string;
}

interface MissingRow {
  id: number;
  sku: string;
  name: string;
  type?: string;
  stock?: number | null;
  option1?: string | null;
  option2?: string | null;
  missing_accounts: MissingAccount[];
}

interface MissingIndex {
  products: Paginated<MissingRow>;
  accounts: ChannelAccountRow[];
  checked_accounts: number;
  unread_accounts: MissingAccount[];
  stats: { active_products: number; missing: number };
}

/** SKU aktif di Paketpas yang belum punya listing di satu atau lebih toko. */
function MissingTab() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<MissingIndex>("/admin/channels/listings/missing", query);
  const rows = data?.products.data ?? [];
  const stats = data?.stats;
  const filtered = ["search", "account"].some((key) => get(key));

  const columns: Column<MissingRow>[] = [
    {
      key: "sku",
      header: "SKU Paketpas",
      primary: true,
      cell: (p) => (
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-1">
            <Sku value={p.sku} />
            {p.type === "bundle" ? <Badge tone="purple">Paket</Badge> : null}
          </div>
          <p className="mt-0.5 truncate text-xs text-stone-500">
            {p.name}
            {[p.option1, p.option2].filter(Boolean).length ? ` · ${[p.option1, p.option2].filter(Boolean).join(" / ")}` : null}
          </p>
        </div>
      ),
    },
    {
      key: "missing",
      header: "Belum ada di toko",
      cell: (p) => (
        <div className="flex flex-wrap gap-1">
          {p.missing_accounts.map((a) => (
            <span key={a.id} className="inline-flex items-center gap-1 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs text-amber-900">
              <MarketplaceMark channel={a.channel} /> {a.name}
            </span>
          ))}
        </div>
      ),
    },
    { key: "stock", header: "Stok", align: "right", cell: (p) => <span className="tabular">{p.type === "bundle" ? "—" : formatNumber(p.stock ?? 0)}</span> },
  ];

  return (
    <div className="space-y-5">
      {data && data.checked_accounts === 0 ? (
        <Alert tone="warning" title="Belum ada katalog toko yang terbaca">
          Tarik katalog toko dulu (menu Toko Marketplace). Tanpa katalog, Paketpas tidak bisa tahu SKU mana yang belum ada di toko.
        </Alert>
      ) : null}
      {data && data.unread_accounts.length > 0 && data.checked_accounts > 0 ? (
        <Alert tone="info" title="Sebagian toko belum dicek">
          Katalog {data.unread_accounts.map((a) => a.name).join(", ")} belum pernah ditarik, jadi toko itu belum ikut dibandingkan.
        </Alert>
      ) : null}

      <StatGrid className="lg:grid-cols-2">
        <StatCard label="SKU aktif di Paketpas" value={stats ? formatNumber(stats.active_products) : "…"} icon={<Icons.tag />} />
        <StatCard
          label="SKU Paketpas belum ada di toko"
          hint={get("account") ? "Di toko yang dipilih" : "Di minimal satu toko"}
          value={stats ? formatNumber(stats.missing) : "…"}
          tone={stats?.missing ? "warning" : "neutral"}
          icon={<Icons.warning />}
        />
      </StatGrid>

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari SKU, nama, atau barcode" className="min-w-0 flex-1" />
            <AccountSelect accounts={data?.accounts ?? []} value={get("account")} onChange={(account) => update({ account })} />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, account: null })}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(p) => p.id}
            loading={isLoading || (isFetching && !data)}
            caption="SKU Paketpas yang belum ada di toko"
            empty={<EmptyState icon={Icons.tag} title="Semua SKU sudah ada di toko" description="Setiap SKU aktif sudah punya listing yang terpasang di toko yang dicek." />}
          />
        )}
        <Pagination meta={data?.products.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="SKU" />
      </Card>
    </div>
  );
}

export default function ChannelListingsPage() {
  const { get, update } = useQueryState();
  const tab = get("tab") === "belum-di-toko" ? "belum-di-toko" : "toko";

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pemetaan SKU"
        summary="Cocokkan SKU di toko dengan SKU Paketpas, dua arah: SKU toko yang belum ada di Paketpas, dan SKU Paketpas yang belum ada di toko."
      />
      <Tabs
        value={tab}
        onValueChange={(value) => update({ tab: value === "toko" ? null : value, status: null, search: null, buka: null })}
        tabs={[
          { value: "toko", label: "SKU toko → Paketpas", content: tab === "toko" ? <ListingsTab /> : null },
          { value: "belum-di-toko", label: "SKU Paketpas → toko", content: tab === "belum-di-toko" ? <MissingTab /> : null },
        ]}
      />
    </div>
  );
}
