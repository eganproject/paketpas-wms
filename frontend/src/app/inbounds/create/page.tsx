"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { InboundForm } from "@/components/inbounds/inbound-form";
import type { InboundFormData } from "@/components/inbounds/types";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";

export default function InboundCreatePage() {
  const { data, error, refetch } = useAdminPage<InboundFormData>("/admin/inbounds/create");

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/inbounds" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Penerimaan Barang
          </Link>
        }
        title="Buat Penerimaan Barang"
        summary="Catat penerimaan barang baru dari pemasok."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <InboundForm data={data} /> : <PageSkeleton />}
    </div>
  );
}
