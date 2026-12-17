"use client";

import { BackLink } from "@/components/products/back-link";
import type { CatalogItem } from "@/components/products/bundle-editor";
import { ProductForm } from "@/components/products/product-form";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function ProductCreatePage() {
  const { get } = useQueryState();
  const { data, error, refetch } = useAdminPage<{ catalog: CatalogItem[]; location_codes?: string[] }>("/admin/products/create");

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/products">Barang</BackLink>}
        title="Tambah Barang"
        summary="Daftarkan barang baru ke master data gudang, atau susun paket bundling dari barang yang sudah ada."
      />
      {error ? (
        <ErrorState error={error} onRetry={() => refetch()} />
      ) : !data ? (
        <PageSkeleton />
      ) : (
        <ProductForm catalog={data.catalog} locationCodes={data.location_codes ?? []} initial={{ name: get("name"), sku: get("sku"), hasVariants: get("type") === "variant" }} />
      )}
    </div>
  );
}
