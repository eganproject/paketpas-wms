"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { ProfitDetail, type ProfitShow } from "@/components/channels/profit-detail";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime } from "@/lib/format";

export default function ChannelProfitDetailPage() {
  const { id } = useQueryState();
  // Kueri yang sama dengan ProfitDetail, jadi tidak dobel ambil data.
  const { data } = useAdminPage<ProfitShow>(id ? `/admin/channels/profit/${id}` : null);

  if (!id) {
    return <EmptyState icon={Icons.chart} title="Pesanan tidak dipilih" description="Buka pesanan dari daftar laba per pesanan." />;
  }

  const order = data?.order;
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/channels/profit" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Kembali ke daftar
          </Link>
        }
        title={order ? `Laba Pesanan ${order.external_order_id}` : "Memuat…"}
        summary={order ? `${order.account?.name ?? "-"} · ${order.ordered_at ? formatDateTime(order.ordered_at) : "-"}` : null}
      />
      <ProfitDetail id={id} variant="page" />
    </div>
  );
}
