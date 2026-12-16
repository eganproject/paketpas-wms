"use client";

import { useState } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { PricePushCard, PriceRuleCard, type PriceRule } from "@/components/channels/price-cards";
import { AccountSelect, CardTitle, firstError, rupiah, type ChannelAccountRow } from "@/components/channels/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Alert, EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import type { Paginated, ValidationErrors } from "@/lib/types";
import { cn } from "@/lib/utils";

interface Quote {
  status: "ok" | "no_price" | "no_cost" | "below_floor" | string;
  price: number | null;
  source_label: string;
  message: string | null;
  sendable: boolean;
  pending: boolean;
  /** Hanya untuk izin fields.cost + fields.profit. */
  cost?: number | null;
  floor?: number | null;
}

interface PriceProduct {
  id: number;
  sku: string;
  name: string;
  base_price: string | number | null;
}

interface PriceListing {
  id: number;
  product_id: number;
  title: string | null;
  variant_name: string | null;
  channel_price: string | number | null;
  price_pushed: string | number | null;
}

interface PriceChange {
  id: number;
  field: string;
  field_label: string;
  old_value: string | null;
  new_value: string | null;
  scope_key: string | null;
  created_at: string;
  user?: { id: number; name: string } | null;
  product?: { id: number; sku: string } | null;
  account?: { id: number; name: string } | null;
}

interface PricesIndex {
  accounts: ChannelAccountRow[];
  account: ChannelAccountRow | null;
  defaultRule: PriceRule | null;
  channelRule: PriceRule | null;
  accountRule: PriceRule | null;
  canViewCost: boolean;
  canUpdate: boolean;
  syncEnabled: boolean;
  products: Paginated<PriceProduct> | null;
  quotes: Record<string, Quote> | [];
  overrides: Record<string, string | number> | [];
  listingsByProduct: Record<string, PriceListing[]> | [];
  preview: PriceListing[];
  stats: { products: number; send: number; held: number; unpriced: number };
  supportsPush: boolean;
  changes: PriceChange[];
}

const asRecord = <T,>(value: Record<string, T> | [] | undefined): Record<string, T> => (value && !Array.isArray(value) ? value : {});
const plain = (value: unknown) => (value === null || value === undefined || value === "" ? "" : String(Number(value)));

function QuoteStatus({ quote }: { quote: Quote | undefined }) {
  if (!quote || quote.status === "no_price") return <Badge>Tidak dikelola</Badge>;
  if (!quote.sendable)
    return (
      <div>
        <Badge tone="danger">Ditahan</Badge>
        {quote.message ? <p className="mt-0.5 text-xs text-red-700">{quote.message}</p> : null}
      </div>
    );
  if (quote.pending) return <Badge tone="warning">Akan dikirim</Badge>;
  return <Badge tone="success">Sama</Badge>;
}

/** Tabel harga per SKU dengan isian harga dasar & harga tetap toko. */
function PriceTable({ data, onPage }: { data: PricesIndex & { account: ChannelAccountRow; products: Paginated<PriceProduct> }; onPage: (page: number) => void }) {
  const { account, products, canViewCost, canUpdate } = data;
  const quotes = asRecord(data.quotes);
  const overrides = asRecord(data.overrides);
  const listingsByProduct = asRecord(data.listingsByProduct);
  const [base, setBase] = useState<Record<string, string>>({});
  const [override, setOverride] = useState<Record<string, string>>({});
  const [errors, setErrors] = useState<ValidationErrors>({});
  const saveBase = useAdminAction({ followRedirect: false });
  const saveOverride = useAdminAction({ followRedirect: false });

  const baseValue = (p: PriceProduct) => base[p.id] ?? plain(p.base_price);
  const overrideValue = (p: PriceProduct) => override[p.id] ?? plain(overrides[p.id]);

  const submitBase = () => {
    setErrors({});
    saveBase.mutate(
      { method: "PUT", path: "/admin/channels/prices/base", body: { account: account.id, base: Object.fromEntries(products.data.map((p) => [p.id, baseValue(p)])) } },
      { onSuccess: () => setBase({}), onError: (e) => (e.isValidation ? setErrors(e.errors) : undefined) },
    );
  };

  const submitOverride = () => {
    setErrors({});
    saveOverride.mutate(
      { method: "PUT", path: `/admin/channels/prices/${account.id}/overrides`, body: { override: Object.fromEntries(products.data.map((p) => [p.id, overrideValue(p)])) } },
      { onSuccess: () => setOverride({}), onError: (e) => (e.isValidation ? setErrors(e.errors) : undefined) },
    );
  };

  const dirty = Object.keys(base).length + Object.keys(override).length;
  const tableError = firstError(errors, ["base", "override"]);

  const columns: Column<PriceProduct>[] = [
    {
      key: "product",
      header: "Barang",
      primary: true,
      cell: (p) => (
        <div className="min-w-0">
          <Sku value={p.sku} />
          <p className="mt-0.5 text-xs text-stone-500">
            {p.name} · {(listingsByProduct[p.id] ?? []).length} listing
          </p>
        </div>
      ),
    },
    ...(canViewCost
      ? [{ key: "cost", header: "HPP", align: "right", cell: (p: PriceProduct) => <span data-cost>{quotes[p.id]?.cost != null ? rupiah(quotes[p.id]?.cost) : "—"}</span> } satisfies Column<PriceProduct>]
      : []),
    {
      key: "base",
      header: "Harga dasar",
      align: "right",
      cell: (p) =>
        canUpdate ? (
          <Input
            type="number"
            min={0}
            step="1"
            inputMode="numeric"
            aria-label={`Harga dasar ${p.sku}`}
            aria-invalid={errors[`base.${p.id}`] ? true : undefined}
            value={baseValue(p)}
            onChange={(e) => setBase((prev) => ({ ...prev, [p.id]: e.target.value }))}
            onClick={(e) => e.stopPropagation()}
            className={cn("h-9 w-32 text-right tabular md:ml-auto", base[p.id] !== undefined && "border-brand-400")}
          />
        ) : (
          <span>{p.base_price !== null ? rupiah(p.base_price) : "—"}</span>
        ),
    },
    {
      key: "override",
      header: "Harga tetap toko",
      align: "right",
      cell: (p) =>
        canUpdate ? (
          <Input
            type="number"
            min={0}
            step="1"
            inputMode="numeric"
            placeholder="ikut aturan"
            aria-label={`Harga tetap ${p.sku} di ${account.name}`}
            aria-invalid={errors[`override.${p.id}`] ? true : undefined}
            value={overrideValue(p)}
            onChange={(e) => setOverride((prev) => ({ ...prev, [p.id]: e.target.value }))}
            className={cn("h-9 w-32 text-right tabular md:ml-auto", override[p.id] !== undefined && "border-brand-400")}
          />
        ) : (
          <span>{overrides[p.id] !== undefined ? rupiah(overrides[p.id]) : "—"}</span>
        ),
    },
    {
      key: "price",
      header: "Harga toko",
      align: "right",
      cell: (p) => {
        const quote = quotes[p.id];
        return quote?.price != null ? (
          <div data-price>
            <span className="font-medium text-ink">{rupiah(quote.price)}</span>
            <p className="text-xs text-stone-500">{quote.source_label}</p>
          </div>
        ) : (
          "—"
        );
      },
    },
    ...(canViewCost
      ? [{ key: "floor", header: "Batas bawah", align: "right", cell: (p: PriceProduct) => <span data-floor>{quotes[p.id]?.floor != null ? rupiah(quotes[p.id]?.floor) : "—"}</span> } satisfies Column<PriceProduct>]
      : []),
    {
      key: "marketplace",
      header: "Di marketplace",
      align: "right",
      cell: (p) => (
        <div className="text-xs text-stone-700">
          {(listingsByProduct[p.id] ?? []).slice(0, 3).map((l) => (
            <p key={l.id} title={l.title ?? undefined}>
              {l.channel_price !== null ? rupiah(l.channel_price) : "—"}
              {l.price_pushed !== null ? <span className="text-stone-400"> (kirim {rupiah(l.price_pushed)})</span> : null}
            </p>
          ))}
        </div>
      ),
    },
    { key: "status", header: "Status", cell: (p) => <QuoteStatus quote={quotes[p.id]} /> },
  ];

  return (
    <>
      {canUpdate ? (
        <div className="flex flex-wrap items-center justify-end gap-2 border-b border-line p-3">
          {dirty > 0 ? <p className="mr-auto text-xs text-stone-500">{dirty} isian berubah, belum disimpan.</p> : null}
          <Button size="sm" variant="secondary" onClick={submitBase} loading={saveBase.isPending}>
            <Icons.check /> Simpan harga dasar
          </Button>
          <Button size="sm" variant="secondary" onClick={submitOverride} loading={saveOverride.isPending}>
            <Icons.check /> Simpan harga tetap toko
          </Button>
        </div>
      ) : null}
      {tableError ? (
        <Alert tone="danger" className="m-3">
          {tableError}
        </Alert>
      ) : null}
      <DataTable rows={products.data} columns={columns} rowKey={(p) => p.id} caption={`Harga per SKU di ${account.name}`} />
      <Pagination meta={products.meta} onPageChange={onPage} label="SKU" />
    </>
  );
}

export default function ChannelPricesPage() {
  const { query, get, update } = useQueryState();
  const { session } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<PricesIndex>("/admin/channels/prices", query);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const { account, stats } = data;
  const quotes = asRecord(data.quotes);
  const header = (
    <PageHeader
      title="Harga per Toko"
      summary="Harga dasar per SKU, aturan markup per channel/toko, dan harga yang akan dikirim. Harga di bawah HPP + margin minimum tidak pernah dikirim."
    />
  );

  if (data.accounts.length === 0 || !account) {
    return (
      <div className="space-y-5">
        {header}
        <Card>
          <EmptyState icon={Icons.store} title="Belum ada toko yang terhubung" description="Hubungkan toko Shopee atau TikTok Shop dulu, lalu petakan listingnya ke SKU internal." />
        </Card>
      </div>
    );
  }

  const scopes = [
    { scope: "default", title: "Bawaan semua toko", rule: data.defaultRule, hint: "Dipakai bila channel dan toko tidak punya aturan sendiri." },
    { scope: `channel:${account.channel}`, title: `Semua toko ${account.channel_label ?? account.channel}`, rule: data.channelRule, hint: "Mengalahkan aturan bawaan untuk channel ini." },
    { scope: `account:${account.id}`, title: `Khusus ${account.name}`, rule: data.accountRule, hint: "Paling khusus: mengalahkan aturan channel dan bawaan." },
  ];
  const filterHref = (filter: string) => `/channels/prices?account=${account.id}&filter=${filter}`;

  return (
    <div className="space-y-5">
      {header}

      <Card className="space-y-3 p-3 sm:p-4">
        <Toolbar>
          <AccountSelect accounts={data.accounts} value={String(account.id)} onChange={(value) => update({ account: value })} placeholder={null} className="sm:w-60" />
          <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari SKU atau nama barang" className="min-w-0 flex-1" />
        </Toolbar>
        <FilterChips
          label="Saring SKU"
          value={get("filter")}
          onChange={(filter) => update({ filter })}
          chips={[
            { value: "", label: "Semua SKU terpetakan", count: stats.products },
            { value: "send", label: "Akan dikirim", count: stats.send },
            { value: "held", label: "Ditahan", count: stats.held },
            { value: "unpriced", label: "Tanpa harga dasar", count: stats.unpriced },
          ]}
        />
      </Card>

      {!data.syncEnabled ? (
        <Alert tone="warning" title="Sinkron otomatis belum dinyalakan di server">
          <span data-sync-disabled>
            Harga tersimpan dan pratinjau di bawah tetap benar, tetapi tidak ada harga yang dikirim sampai sinkron dinyalakan oleh admin Paketpas.
            {session?.user.is_platform_admin ? " (Server: CHANNEL_SYNC_ENABLED.)" : null}
          </span>
        </Alert>
      ) : null}

      <StatGrid>
        <StatCard label="SKU terpetakan" value={formatNumber(stats.products)} icon={<Icons.tag />} />
        <StatCard label="Akan dikirim" value={formatNumber(stats.send)} tone={stats.send ? "warning" : "neutral"} href={filterHref("send")} icon={<Icons.upload />} />
        <StatCard label="Ditahan (batas bawah/HPP)" value={formatNumber(stats.held)} tone={stats.held ? "danger" : "neutral"} href={filterHref("held")} icon={<Icons.warning />} />
        <StatCard label="Tanpa harga dasar" value={formatNumber(stats.unpriced)} href={filterHref("unpriced")} icon={<Icons.info />} />
      </StatGrid>

      <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        <PricePushCard key={`${account.id}-${account.price_push_enabled}`} account={account} supportsPush={data.supportsPush} canUpdate={data.canUpdate} />
        {scopes.map((scope) => (
          <PriceRuleCard
            key={`${scope.scope}-${scope.rule?.id ?? "baru"}-${JSON.stringify(scope.rule)}`}
            scope={scope.scope}
            title={scope.title}
            hint={scope.hint}
            rule={scope.rule}
            accountId={account.id}
            canUpdate={data.canUpdate}
          />
        ))}
      </div>

      <Card className="overflow-hidden">
        {!data.products || data.products.data.length === 0 ? (
          <EmptyState icon={Icons.tag} title="Tidak ada SKU" description="Hanya SKU yang sudah dipetakan ke listing toko ini yang tampil. Ubah filter bila sedang menyaring." />
        ) : (
          <PriceTable
            key={`${account.id}-${data.products.meta.current_page}-${get("filter")}-${get("search")}`}
            data={{ ...data, account, products: data.products }}
            onPage={(page) => update({ page }, { resetPage: false })}
          />
        )}
      </Card>

      <div className="grid gap-4 xl:grid-cols-2">
        <Card className="p-4 sm:p-5" data-preview>
          <CardTitle
            title={`Pratinjau kiriman berikutnya (${formatNumber(data.preview.length)} listing)`}
            description={
              account.price_push_enabled && data.syncEnabled
                ? "Dikirim pada jalan berikutnya."
                : `Tidak dikirim selama kirim harga toko ini mati${data.syncEnabled ? "" : " atau sinkron server mati"}.`
            }
          />
          {data.preview.length === 0 ? (
            <p className="mt-3 text-sm text-stone-500">Tidak ada harga yang berubah.</p>
          ) : (
            <>
              <ul className="mt-3 divide-y divide-line text-sm">
                {data.preview.slice(0, 50).map((listing) => (
                  <li key={listing.id} className="flex items-center justify-between gap-3 py-2" data-preview-listing={listing.id}>
                    <span className="min-w-0 truncate">
                      {listing.title}
                      {listing.variant_name ? ` · ${listing.variant_name}` : null}
                    </span>
                    <span className="shrink-0 text-xs tabular">
                      {listing.price_pushed !== null ? rupiah(listing.price_pushed) : listing.channel_price !== null ? rupiah(listing.channel_price) : "—"}
                      {" → "}
                      <span className="font-medium text-ink">{rupiah(quotes[listing.product_id]?.price)}</span>
                    </span>
                  </li>
                ))}
              </ul>
              {data.preview.length > 50 ? <p className="mt-2 text-xs text-stone-500">dan {formatNumber(data.preview.length - 50)} listing lain.</p> : null}
            </>
          )}
        </Card>

        <Card className="p-4 sm:p-5" data-history>
          <CardTitle title="Riwayat perubahan harga" />
          {data.changes.length === 0 ? (
            <p className="mt-3 text-sm text-stone-500">Belum ada perubahan.</p>
          ) : (
            <ul className="mt-3 divide-y divide-line text-[13px]">
              {data.changes.map((change) => (
                <li key={change.id} className="py-2" data-change={change.id}>
                  <span className="font-medium text-ink">{change.field_label}</span> {change.product ? <Sku value={change.product.sku} /> : null}{" "}
                  {change.scope_key ? <span className="text-stone-500">({change.scope_key === "default" ? "bawaan" : (change.account?.name ?? change.scope_key)})</span> : null}: {change.old_value ?? "—"} →{" "}
                  {change.new_value ?? "—"}
                  <span className="block text-xs text-stone-500">
                    {change.user?.name ?? "sistem"}, {formatDateTime(change.created_at)}
                  </span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>
    </div>
  );
}
