"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { useRedirectingPage } from "@/components/inbounds/use-redirecting-page";
import { TransferForm } from "@/components/transfers/transfer-form";
import type { TransferFormData } from "@/components/transfers/types";
import { Badge } from "@/components/ui/badge";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useQueryState } from "@/hooks/use-query-state";

export default function TransferEditPage() {
  const { id } = useQueryState();
  // Dokumen yang sudah diproses dijawab Laravel dengan redirect ke detail.
  const { data, error, refetch } = useRedirectingPage<TransferFormData>(id ? `/admin/transfers/${id}/edit` : null);

  if (!id) {
    return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar pindah stok." />;
  }

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href={`/transfers/detail?id=${id}`} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> {data?.code ?? "Detail dokumen"}
          </Link>
        }
        title={
          <span className="inline-flex flex-wrap items-center gap-2">
            <span className="font-mono">{data?.code ?? "Ubah Pindah Stok"}</span> <Badge tone="neutral">Draf</Badge>
          </span>
        }
        summary="Perbarui draf pindah stok yang belum diproses."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data?.transfer ? <TransferForm key={data.transfer.id} data={data} /> : <PageSkeleton />}
    </div>
  );
}
