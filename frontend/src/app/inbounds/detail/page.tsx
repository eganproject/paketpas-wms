"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { InboundActions, InboundDetail, InboundStatusBadge, inboundSubtitle } from "@/components/inbounds/inbound-detail";
import type { InboundShow } from "@/components/inbounds/types";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function InboundDetailPage() {
  const { id } = useQueryState();
  // Kueri yang sama dengan InboundDetail, jadi tidak dobel ambil data.
  const { data } = useAdminPage<InboundShow>(id ? `/admin/inbounds/${id}` : null);

  if (!id) {
    return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penerimaan barang." />;
  }

  const inbound = data?.inbound;
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/inbounds" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Penerimaan Barang
          </Link>
        }
        title={
          inbound ? (
            <span className="inline-flex flex-wrap items-center gap-2">
              <span className="font-mono">{inbound.code}</span> <InboundStatusBadge inbound={inbound} />
            </span>
          ) : (
            "Memuat…"
          )
        }
        summary={inbound ? inboundSubtitle(inbound) : null}
        actions={inbound ? <InboundActions inbound={inbound} /> : null}
      />
      <InboundDetail id={id} variant="page" />
    </div>
  );
}
