"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { TransferForm } from "@/components/transfers/transfer-form";
import type { TransferFormData } from "@/components/transfers/types";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function TransferCreatePage() {
  const { get } = useQueryState();
  const { data, error, refetch } = useAdminPage<TransferFormData>("/admin/transfers/create");

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/transfers" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Pindah Stok
          </Link>
        }
        title="Buat Pindah Stok"
        summary="Pindahkan stok layak jual dari satu gudang ke gudang lain."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <TransferForm data={data} from={get("from") || null} /> : <PageSkeleton />}
    </div>
  );
}
