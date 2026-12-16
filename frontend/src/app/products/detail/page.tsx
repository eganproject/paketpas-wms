"use client";

import Link from "next/link";
import { ProductDetail, type ProductShow } from "@/components/products/product-detail";
import { Icons } from "@/components/icons";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

export default function ProductDetailPage() {
  const { id } = useQueryState();
  // Kueri yang sama dengan ProductDetail (halaman 1), jadi tidak dobel ambil data.
  const { data } = useAdminPage<ProductShow>(id ? `/admin/products/${id}` : null);

  if (!id) {
    return <EmptyState title="Barang tidak dipilih" description="Buka barang dari daftar barang." />;
  }

  const product = data?.product;
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/products" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Barang
          </Link>
        }
        title={product?.name ?? "Memuat…"}
        summary={product ? (product.is_bundle ? "Paket bundling, dirakit dari barang di bawah." : product.barcode ? `Barcode ${product.barcode}` : "Tanpa barcode") : null}
      />
      <ProductDetail id={id} variant="page" />
    </div>
  );
}
