"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { TransferActions, TransferDetail, TransferStatusBadge, transferRoute } from "@/components/transfers/transfer-detail";
import type { TransferShow } from "@/components/transfers/types";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function TransferDetailPage() {
  const { id } = useQueryState();
  // Kueri yang sama dengan TransferDetail, jadi tidak dobel ambil data.
  const { data } = useAdminPage<TransferShow>(id ? `/admin/transfers/${id}` : null);

  if (!id) {
    return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari daftar pindah stok." />;
  }

  const transfer = data?.transfer;
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/transfers" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Pindah Stok
          </Link>
        }
        title={
          transfer ? (
            <span className="inline-flex flex-wrap items-center gap-2">
              <span className="font-mono">{transfer.code}</span> <TransferStatusBadge transfer={transfer} />
            </span>
          ) : (
            "Memuat…"
          )
        }
        summary={transfer ? transferRoute(transfer) : null}
        actions={transfer ? <TransferActions transfer={transfer} /> : null}
      />
      <TransferDetail id={id} variant="page" />
    </div>
  );
}
