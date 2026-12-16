"use client";

import { BackLink, StatusBadge, useDocumentPage } from "@/components/adjustments/shared";
import { OpnameActions, OpnameBody, type OpnameShow } from "@/components/opnames/opname-detail";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate } from "@/lib/format";

export default function OpnameDetailPage() {
  const { id, query, get, update } = useQueryState();
  const { data, error, refetch } = useDocumentPage<OpnameShow>(id ? `/admin/opnames/${id}` : null, query, { refetchOnWindowFocus: false });

  if (!id) return <EmptyState title="Sesi tidak dipilih" description="Buka sesi dari daftar stok opname." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;

  const opname = data.opname;
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/opnames" label="Stok Opname" />}
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono">{opname.code}</span>
            <StatusBadge doc={opname} />
          </span>
        }
        summary={`${opname.scope_label} · ${formatDate(opname.date)}`}
        actions={<OpnameActions opname={opname} />}
      />
      <OpnameBody data={data} get={get} update={update} reload={() => void refetch()} />
    </div>
  );
}
