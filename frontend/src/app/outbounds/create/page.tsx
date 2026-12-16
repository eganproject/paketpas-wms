"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { OutboundForm } from "@/components/outbounds/outbound-form";
import type { OutboundFormData } from "@/components/outbounds/types";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";

export default function OutboundCreatePage() {
  const { data, error, refetch } = useAdminPage<OutboundFormData>("/admin/outbounds/create");

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/outbounds" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Penjualan Manual
          </Link>
        }
        title="Buat Penjualan Manual"
        summary="Catat penjualan di luar marketplace yang barangnya keluar dari gudang."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <OutboundForm data={data} /> : <PageSkeleton />}
    </div>
  );
}
