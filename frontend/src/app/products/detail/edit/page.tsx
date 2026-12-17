"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/products/back-link";
import type { CatalogItem } from "@/components/products/bundle-editor";
import { ProductForm, type EditableProduct } from "@/components/products/product-form";
import { Button } from "@/components/ui/button";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

interface ProductEdit {
  product: EditableProduct;
  catalog: CatalogItem[];
  location_codes?: string[];
  locked_to_single?: boolean;
}

export default function ProductEditPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useAdminPage<ProductEdit>(id ? `/admin/products/${id}/edit` : null);

  if (!id) {
    return <EmptyState title="Barang tidak dipilih" description="Buka barang dari daftar barang." />;
  }

  const product = data?.product;
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href={`/products/detail?id=${id}`}>Kartu stok</BackLink>}
        title={product?.name ?? "Memuat…"}
        summary={product ? (product.is_bundle ? "Perbarui identitas paket dan susunan barang di dalamnya." : "Perbarui identitas, klasifikasi, dan batas stok barang.") : null}
        actions={
          product ? (
            <Button asChild variant="secondary">
              <Link href={`/products/detail?id=${product.id}`}>
                <Icons.eye /> {product.is_bundle ? "Detail Paket" : "Kartu Stok"}
              </Link>
            </Button>
          ) : null
        }
      />
      {error ? (
        <ErrorState error={error} onRetry={() => refetch()} />
      ) : !data || !product ? (
        <PageSkeleton />
      ) : (
        <ProductForm key={product.id} product={product} catalog={data.catalog} locationCodes={data.location_codes ?? []} lockedToSingle={Boolean(data.locked_to_single)} />
      )}
    </div>
  );
}
