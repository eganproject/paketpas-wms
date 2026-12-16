"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { SupplierDetail } from "@/components/suppliers/supplier-detail";
import type { SupplierShow } from "@/components/suppliers/types";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { linkHref } from "@/lib/routes";

export default function SupplierDetailPage() {
  const { id } = useQueryState();
  // Kueri yang sama dengan SupplierDetail (halaman 1), jadi tidak dobel ambil data.
  const { data } = useAdminPage<SupplierShow>(id ? `/admin/suppliers/${id}` : null);

  if (!id) {
    return <EmptyState title="Pemasok tidak dipilih" description="Buka pemasok dari daftar pemasok." />;
  }

  const supplier = data?.supplier;
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/suppliers" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Pemasok
          </Link>
        }
        title={supplier?.name ?? "Memuat…"}
        summary={supplier ? `Kode ${supplier.code}` : null}
        actions={
          <Can ability="suppliers.update">
            <Button asChild variant="primary">
              <Link href={linkHref(`/admin/suppliers/${id}/edit`)}>
                <Icons.pencil /> Ubah
              </Link>
            </Button>
          </Can>
        }
      />
      <SupplierDetail id={id} variant="page" />
    </div>
  );
}
