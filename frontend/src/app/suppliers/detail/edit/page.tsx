"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { SupplierForm } from "@/components/suppliers/supplier-form";
import type { SupplierFormData } from "@/components/suppliers/types";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function SupplierEditPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useAdminPage<SupplierFormData>(id ? `/admin/suppliers/${id}/edit` : null);

  if (!id) {
    return <EmptyState title="Pemasok tidak dipilih" description="Buka pemasok dari daftar pemasok." />;
  }

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/suppliers" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Pemasok
          </Link>
        }
        title={data?.supplier?.name ?? "Ubah Pemasok"}
        summary="Perbarui data kontak dan status pemasok."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data?.supplier ? <SupplierForm key={data.supplier.id} data={data} /> : <PageSkeleton />}
    </div>
  );
}
