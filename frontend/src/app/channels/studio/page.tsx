"use client";

import { CopyWizard } from "@/components/channels/studio/copy-wizard";
import { BatchesPanel, UpdatesPanel } from "@/components/channels/studio/panels";
import type { StudioIndex } from "@/components/channels/studio/types";
import { Icons } from "@/components/icons";
import { Alert, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";

const TABS = ["salin", "pembaruan", "riwayat"] as const;

export default function ListingStudioPage() {
  const { query, get, update } = useQueryState();
  const requested = get("tab");
  const { data, isLoading, error, refetch } = useAdminPage<StudioIndex>("/admin/channels/studio", query, {
    refetchInterval: requested === "riwayat" ? 5000 : false,
  });

  const header = (
    <PageHeader
      title="Salin & Terbitkan Produk"
      summary="Terbitkan produk Paketpas ke Shopee/TikTok Shop, salin produk dari satu toko ke toko lain, dan kirim ulang perubahan master."
    />
  );

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-5">
        {header}
        <PageSkeleton />
      </div>
    );
  }

  const tab = (TABS as readonly string[]).includes(requested) ? requested : data.canPublish ? "salin" : "riwayat";
  const supported = data.accounts.filter((a) => a.supported && a.usable);

  return (
    <div className="space-y-5">
      {header}

      <StatGrid>
        <StatCard label="Kiriman berjalan" value={formatNumber(data.stats.running)} tone={data.stats.running ? "brand" : "neutral"} icon={<Icons.spinner />} />
        <StatCard label="Produk terbit dari Paketpas" value={formatNumber(data.stats.published)} icon={<Icons.store />} />
        <StatCard label="Berhasil 30 hari" value={formatNumber(data.stats.success_30d)} tone="success" icon={<Icons.circleCheck />} />
        <StatCard label="Gagal 30 hari" value={formatNumber(data.stats.failed_30d)} tone={data.stats.failed_30d ? "danger" : "neutral"} icon={<Icons.circleX />} />
      </StatGrid>

      {supported.length === 0 ? <Alert tone="warning">Belum ada toko Shopee atau TikTok Shop yang tersambung. Sambungkan toko dulu di menu Toko Marketplace.</Alert> : null}

      <Tabs
        value={tab}
        onValueChange={(value) => update({ tab: value, status: null, account: null, mode: null, changed: null, search: null, page: null })}
        tabs={[
          {
            value: "salin",
            label: "Salin & terbitkan",
            hidden: !data.canPublish,
            content: <CopyWizard accounts={data.accounts} maxItems={data.maxItems} prepareChunk={data.prepareChunk} />,
          },
          { value: "pembaruan", label: "Perbarui dari master", content: tab === "pembaruan" ? <UpdatesPanel canPublish={data.canPublish} /> : null },
          { value: "riwayat", label: "Riwayat", content: <BatchesPanel data={data} /> },
        ]}
      />
    </div>
  );
}
