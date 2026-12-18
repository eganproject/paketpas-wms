"use client";

import Link from "next/link";
import { BackLink, useDocumentPage } from "@/components/adjustments/shared";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import { PickStation } from "./pick-station";
import { SortStation } from "./sort-station";
import type { BatchState } from "./types";

/**
 * Kerangka halaman stasiun ambil/sortir. GET stasiun dialihkan Laravel ke
 * stasiun yang benar bila tahap gelombangnya sudah berganti.
 */
export function StationPage({ kind }: { kind: "pick" | "sort" }) {
  const { id } = useQueryState();
  const { data, error, refetch } = useDocumentPage<BatchState>(id ? `/admin/pick-batches/${id}/${kind}` : null, undefined, { refetchOnWindowFocus: false });

  if (!id) return <EmptyState title="Gelombang tidak dipilih" description="Buka gelombang dari daftar Picking Gelombang." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/pick-batches" label="Picking Gelombang" />}
        title={
          <span>
            {kind === "pick" ? "Ambil barang" : "Sortir ke slot"} · <span className="font-mono">{data.batch.code}</span>
          </span>
        }
        summary={`${formatNumber(data.progress.orders)} pesanan · ${formatNumber(data.progress.quantity)} unit`}
        actions={
          <Button asChild variant="secondary">
            <Link href={`/pick-batches/detail?id=${data.batch.id}`}>
              <Icons.list /> Detail
            </Link>
          </Button>
        }
      />
      {kind === "pick" ? <PickStation key={`${data.batch.id}-${data.batch.status}`} initial={data} /> : <SortStation key={`${data.batch.id}-${data.batch.status}`} initial={data} />}
    </div>
  );
}
