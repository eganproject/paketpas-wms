"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { statusTone } from "@/components/inbounds/types";
import { OutboundActions, OutboundDetail, outboundBack, outboundSubtitle } from "@/components/outbounds/outbound-detail";
import type { OutboundShow } from "@/components/outbounds/types";
import { Badge } from "@/components/ui/badge";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function OutboundDetailPage() {
  const { id } = useQueryState();
  // Kueri yang sama dengan OutboundDetail, jadi tidak dobel ambil data.
  const { data } = useAdminPage<OutboundShow>(id ? `/admin/outbounds/${id}` : null);

  if (!id) {
    return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar penjualan manual atau pesanan." />;
  }

  const outbound = data?.outbound;
  const back = outboundBack(outbound);
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href={back.href} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> {back.label}
          </Link>
        }
        title={
          outbound ? (
            <span className="inline-flex flex-wrap items-center gap-2">
              <span className="font-mono">{outbound.code}</span>
              <Badge tone={statusTone(outbound.status_variant)} dot>
                {outbound.status_label}
              </Badge>
            </span>
          ) : (
            "Memuat…"
          )
        }
        summary={outbound ? outboundSubtitle(outbound) : null}
        actions={outbound ? <OutboundActions outbound={outbound} /> : null}
      />
      <OutboundDetail id={id} variant="page" />
    </div>
  );
}
