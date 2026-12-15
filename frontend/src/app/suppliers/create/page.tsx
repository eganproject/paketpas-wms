"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { SupplierForm } from "@/components/suppliers/supplier-form";
import type { SupplierFormData } from "@/components/suppliers/types";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";

export default function SupplierCreatePage() {
  const { data, error, refetch } = useAdminPage<SupplierFormData>("/admin/suppliers/create");

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/suppliers" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Pemasok
          </Link>
        }
        title="Tambah Pemasok"
        summary="Daftarkan pemasok baru untuk dipakai pada dokumen penerimaan barang."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <SupplierForm data={data} /> : <PageSkeleton />}
    </div>
  );
}
