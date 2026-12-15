"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { BackLink, useDocumentPage } from "@/components/adjustments/shared";
import { OpnameStation } from "@/components/opnames/station";
import type { Opname, OpnameProgress } from "@/components/opnames/types";
import { Button } from "@/components/ui/button";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate } from "@/lib/format";

export default function OpnameStationPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useDocumentPage<{ opname: Opname; progress: OpnameProgress }>(id ? `/admin/opnames/${id}/station` : null);

  if (!id) return <EmptyState title="Sesi tidak dipilih" description="Buka sesi dari daftar stok opname." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/opnames" label="Stok Opname" />}
        title={<span className="font-mono">{data.opname.code}</span>}
        summary={`${data.opname.scope_label} · ${formatDate(data.opname.date)}`}
        actions={
          <Button asChild variant="secondary">
            <Link href={`/opnames/detail?id=${data.opname.id}`}>
              <Icons.list /> Daftar &amp; Hasil
            </Link>
          </Button>
        }
      />
      <OpnameStation key={data.opname.id} opname={data.opname} initialProgress={data.progress} />
    </div>
  );
}
