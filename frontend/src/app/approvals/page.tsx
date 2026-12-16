"use client";

import { Icons, type LucideIcon } from "@/components/icons";
import { ApprovalDocumentCard, type ApprovalDocument, type ApprovalGroupConfig } from "@/components/approvals/approval-document";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Button } from "@/components/ui/button";
import { FilterBar, toOptions } from "@/components/ui/filter-bar";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface ApprovalGroup extends ApprovalGroupConfig {
  icon: string;
  documents: Paginated<ApprovalDocument>;
}

interface ApprovalsIndex {
  groups: Record<string, ApprovalGroup>;
  total: number;
  types: Array<{ key: string; label: string; icon: string }>;
  counts?: Record<string, number>;
  submitters?: Array<{ id: number; name: string }>;
}

/** Di tampilan "Semua", tiap jenis hanya menampilkan beberapa dokumen teratas supaya halaman tidak panjang. */
const PREVIEW = 3;

/** Ikon per jenis dokumen (nama ikon Blade tidak sama dengan set ikon baru). */
const TYPE_ICONS: Record<string, LucideIcon> = {
  inbound: Icons.packageCheck,
  outbound: Icons.truck,
  return: Icons.returnArrow,
  adjustment: Icons.sliders,
  disposal: Icons.trash,
  opname: Icons.listChecks,
};

export default function ApprovalsPage() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<ApprovalsIndex>("/admin/approvals", query);
  const filter = get("type");

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const groups = Object.values(data.groups ?? {}).filter((group) => group.documents.data.length > 0);
  const counts = data.counts ?? {};

  return (
    <div className="space-y-5">
      <PageHeader
        title="Persetujuan"
        summary="Dokumen yang diajukan dan menunggu keputusan Anda. Menyetujui berarti stok langsung bergerak."
        actions={
          <Badge tone={data.total > 0 ? "warning" : "success"} dot>
            {formatNumber(data.total)} dokumen
          </Badge>
        }
      />

      <FilterBar
        search="Cari nomor dokumen…"
        chips={{
          key: "type",
          label: "Jenis dokumen",
          chips: data.types.map((type) => ({ value: type.key, label: type.label, count: counts[type.key] ?? null })),
        }}
        filters={[
          { kind: "date", label: "Diajukan", primary: true },
          { kind: "select", key: "submitter", label: "Pengaju", options: toOptions(data.submitters), primary: true },
        ]}
      />

      {data.total === 0 ? (
        <Card>
          <EmptyState icon={Icons.circleCheck} title="Tidak ada yang menunggu" description="Semua dokumen sudah diputuskan. Pengajuan baru akan muncul di sini." />
        </Card>
      ) : (
        <div className="space-y-6">
          {groups.map((group) => {
            const Icon = TYPE_ICONS[group.key] ?? Icons.clipboardCheck;
            return (
              <section key={group.key} aria-labelledby={`approval-group-${group.key}`} className="space-y-3">
                <div className="flex items-center gap-2">
                  <span className="inline-flex size-8 items-center justify-center rounded-lg bg-stone-100 text-stone-700" aria-hidden="true">
                    <Icon className="size-4" />
                  </span>
                  <h2 id={`approval-group-${group.key}`} className="text-sm font-semibold text-ink">
                    {group.label}
                  </h2>
                  <span className="text-xs text-stone-400">({formatNumber(group.documents.meta.total)})</span>
                </div>
                <div className="space-y-3">
                  {(filter ? group.documents.data : group.documents.data.slice(0, PREVIEW)).map((document) => (
                    <ApprovalDocumentCard key={document.id} group={group} document={document} filter={filter} />
                  ))}
                </div>
                {filter ? (
                  <Pagination meta={group.documents.meta} onPageChange={(page) => update({ [group.key]: page }, { resetPage: false })} label="dokumen" />
                ) : (group.documents.meta.total ?? 0) > PREVIEW ? (
                  <Button variant="secondary" size="sm" onClick={() => update({ type: group.key })}>
                    Lihat semua {formatNumber(group.documents.meta.total)} {group.label.toLowerCase()}
                    <Icons.chevronRight />
                  </Button>
                ) : null}
              </section>
            );
          })}
        </div>
      )}
    </div>
  );
}
