"use client";

import type { WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { AccountSettingsForm } from "@/components/channels/account-settings-form";
import { MarketplaceMark, type ChannelAccountRow } from "@/components/channels/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Alert, EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDateTime, formatNumber, formatRelative } from "@/lib/format";
import { cn } from "@/lib/utils";

interface SyncRunRow {
  id: number;
  channel_account_id: number;
  operation: string;
  status: string;
  status_label: string;
  started_at: string | null;
}

interface ChannelsIndex {
  accounts: ChannelAccountRow[];
  lastRuns: Record<string, SyncRunRow[]> | [];
  syncEnabled: boolean;
  warehouses?: WarehouseOption[];
  connectError?: string | null;
  missingCredentials?: Record<string, string[]>;
}

const CHANNEL_TITLES: Record<string, string> = { shopee: "Shopee", tiktok_shop: "TikTok Shop" };

/** Tombol hubungkan toko belum bisa dipakai karena kunci aplikasi marketplace belum diisi. */
function MissingCredentials({ missing, platformAdmin }: { missing: Record<string, string[]>; platformAdmin: boolean }) {
  const entries = Object.entries(missing).filter(([, keys]) => keys.length > 0);
  if (entries.length === 0) return null;

  return (
    <>
      {entries.map(([channel, keys]) => {
        const title = CHANNEL_TITLES[channel] ?? channel;
        return (
          <Alert key={channel} tone="warning" title={`Hubungkan toko ${title} belum bisa dipakai.`}>
            <span data-missing-credentials={channel}>
              {platformAdmin ? (
                <>
                  Kunci aplikasi yang belum diisi: {keys.join(", ")}.{" "}
                  <Link href="/platform/marketplace-credentials" className="font-medium underline">
                    Isi di Kunci Marketplace
                  </Link>
                </>
              ) : (
                <>Admin Paketpas belum mengisi kunci aplikasi {title}. Hubungi admin Paketpas.</>
              )}
            </span>
          </Alert>
        );
      })}
    </>
  );
}

const RUN_NAMES: Array<[string, string]> = [
  ["orders_pull", "Pesanan"],
  ["stock_push", "Stok"],
  ["listings_pull", "Katalog"],
  ["returns_pull", "Retur"],
];

function AccountCard({ account, runs, warehouses }: { account: ChannelAccountRow; runs: SyncRunRow[]; warehouses?: WarehouseOption[] }) {
  const listings = account.listings_count ?? 0;
  const unmapped = listings - (account.mapped_count ?? 0);
  const pendingReturns = account.pending_returns_count ?? 0;
  const mappedPct = listings > 0 ? Math.round(((account.mapped_count ?? 0) / listings) * 100) : 0;
  const byOperation = new Map(runs.map((run) => [run.operation, run]));

  return (
    <Card className="flex flex-col p-4 sm:p-5" data-account={account.id}>
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <div className="flex items-center gap-2">
            <MarketplaceMark channel={account.channel} marketplace={account.marketplace} />
            <h2 className="truncate text-[15px] font-semibold text-ink">{account.name}</h2>
          </div>
          <p className="mt-1 text-xs text-stone-500">
            ID toko <span className="font-mono">{account.external_shop_id}</span>
            {account.region ? ` · ${account.region}` : null}
            {account.environment && account.environment !== "live" ? <span className="text-amber-700"> · {account.environment_label}</span> : null}
          </p>
        </div>
        <Badge tone={account.status_tone ?? "neutral"} dot>
          {account.status_label}
        </Badge>
      </div>

      <dl className="mt-4 grid grid-cols-3 gap-3">
        <div>
          <dt className="text-xs text-stone-500">Listing</dt>
          <dd className="mt-0.5 text-lg font-semibold tabular text-ink">{formatNumber(listings)}</dd>
        </div>
        <div>
          <dt className="text-xs text-stone-500">Belum dipetakan</dt>
          <dd className={cn("mt-0.5 text-lg font-semibold tabular", unmapped > 0 ? "text-amber-700" : "text-ink")}>
            <Link href={`/channels/listings?account=${account.id}&status=unmapped`} className="hover:underline">
              {formatNumber(unmapped)}
            </Link>
          </dd>
        </div>
        <div>
          <dt className="text-xs text-stone-500">Retur perlu pemetaan</dt>
          <dd className={cn("mt-0.5 text-lg font-semibold tabular", pendingReturns > 0 ? "text-amber-700" : "text-ink")}>
            <Link href={`/channels/returns?account=${account.id}&link=needs_mapping`} className="hover:underline">
              {formatNumber(pendingReturns)}
            </Link>
          </dd>
        </div>
      </dl>

      {listings > 0 ? (
        <div className="mt-3">
          <div className="h-1.5 overflow-hidden rounded-full bg-stone-100" role="img" aria-label={`${mappedPct}% listing sudah dipetakan`}>
            <div className={cn("h-full rounded-full", mappedPct === 100 ? "bg-emerald-500" : "bg-amber-500")} style={{ width: `${mappedPct}%` }} />
          </div>
          <p className="mt-1 text-[11px] text-stone-500">{mappedPct}% listing sudah dipetakan ke SKU internal</p>
        </div>
      ) : null}

      <div className="mt-4 space-y-1 text-xs text-stone-500">
        <p>Token berlaku sampai: {account.access_token_expires_at ? formatDateTime(account.access_token_expires_at) : "—"}</p>
        <p>
          Pesanan terakhir ditarik: {account.last_order_poll_at ? formatRelative(account.last_order_poll_at) : "belum pernah"} · Webhook terakhir:{" "}
          {account.last_webhook_at ? formatRelative(account.last_webhook_at) : "belum ada"}
        </p>
        <p>Stok terakhir dikirim: {account.last_stock_push_at ? formatRelative(account.last_stock_push_at) : "belum pernah"}</p>
        {RUN_NAMES.map(([operation, name]) => {
          const run = byOperation.get(operation);
          if (!run) return null;
          return (
            <p key={operation}>
              {name}:{" "}
              <span className={cn(run.status === "failed" && "font-medium text-red-700", ["throttled", "partial"].includes(run.status) && "font-medium text-amber-700")}>
                {run.status_label}
              </span>{" "}
              {run.started_at ? formatRelative(run.started_at) : null}
            </p>
          );
        })}
      </div>

      {account.last_error ? (
        <p className="mt-3 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700" data-last-error>
          {account.last_error}
        </p>
      ) : null}

      <Can ability="channels.update">
        <AccountSettingsForm account={account} warehouses={warehouses} />
      </Can>
    </Card>
  );
}

export default function ChannelsPage() {
  const { session } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<ChannelsIndex>("/admin/channels");

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const accounts = data.accounts;
  const lastRuns = Array.isArray(data.lastRuns) ? {} : data.lastRuns;
  const connected = accounts.filter((a) => a.status_tone === "success").length;
  const unmapped = accounts.reduce((sum, a) => sum + (a.listings_count ?? 0) - (a.mapped_count ?? 0), 0);
  const pendingReturns = accounts.reduce((sum, a) => sum + (a.pending_returns_count ?? 0), 0);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Toko Marketplace"
        summary="Toko Shopee/TikTok Shop yang terhubung ke akun ini, beserta pengaturan sinkronnya."
        actions={
          <Can ability="channels.connect">
            {/* Otorisasi di situs marketplace tetap lewat halaman Laravel (pindah halaman penuh). */}
            <Button asChild>
              <a href="/admin/channels/shopee/connect">
                <Icons.plus /> Hubungkan toko Shopee
              </a>
            </Button>
            <Button asChild variant="secondary">
              <a href="/admin/channels/tiktok-shop/connect">
                <Icons.plus /> Hubungkan toko TikTok Shop
              </a>
            </Button>
          </Can>
        }
      />

      {data.connectError ? (
        <Alert tone="danger" title="Toko belum terhubung">
          <span data-connect-error>{data.connectError}</span>
        </Alert>
      ) : null}

      {data.missingCredentials ? <MissingCredentials missing={data.missingCredentials} platformAdmin={Boolean(session?.user.is_platform_admin)} /> : null}

      {!data.syncEnabled ? (
        <Alert tone="warning" title="Sinkron otomatis belum dinyalakan di server">
          <span data-sync-disabled>
            Pengaturan di bawah tersimpan, tetapi pesanan, stok, dan retur baru berjalan setelah sinkron dinyalakan oleh admin Paketpas.
            {session?.user.is_platform_admin ? " (Server: CHANNEL_SYNC_ENABLED, lihat DEPLOY.md bagian 11.)" : null}
          </span>
        </Alert>
      ) : null}

      {accounts.length === 0 ? (
        <Card>
          <EmptyState
            icon={Icons.store}
            title="Belum ada toko yang terhubung"
            description="Hubungkan toko Shopee atau TikTok Shop untuk mulai menarik pesanan dan mengirim stok dari Paketpas."
          />
        </Card>
      ) : (
        <>
          <StatGrid>
            <StatCard label="Toko" value={formatNumber(accounts.length)} hint={`${formatNumber(connected)} terhubung`} icon={<Icons.store />} />
            <StatCard
              label="Belum dipetakan"
              value={formatNumber(unmapped)}
              tone={unmapped > 0 ? "warning" : "neutral"}
              hint="Listing tanpa SKU internal"
              href="/channels/listings?status=unmapped"
              icon={<Icons.tag />}
            />
            <StatCard
              label="Retur perlu pemetaan"
              value={formatNumber(pendingReturns)}
              tone={pendingReturns > 0 ? "warning" : "neutral"}
              hint="Menunggu SKU dipasangkan"
              href="/channels/returns?link=needs_mapping"
              icon={<Icons.returnArrow />}
            />
            <StatCard
              label="Kirim stok menyala"
              value={formatNumber(accounts.filter((a) => a.stock_push_enabled).length)}
              hint={`dari ${formatNumber(accounts.length)} toko`}
              icon={<Icons.upload />}
            />
          </StatGrid>

          <div className="grid gap-4 xl:grid-cols-2">
            {accounts.map((account) => (
              <AccountCard key={account.id} account={account} runs={lastRuns[String(account.id)] ?? []} warehouses={data.warehouses} />
            ))}
          </div>
        </>
      )}
    </div>
  );
}
