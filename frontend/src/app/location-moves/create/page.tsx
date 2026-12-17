"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { LocationMoveFormView } from "@/components/locations/move-form";
import type { LocationMoveForm } from "@/components/locations/types";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";

/**
 * Putaway / pindah lokasi. ?warehouse=&products[]= mengisi baris dari antrean
 * putaway; ?from=&to=&product= mengisi satu baris (dari halaman lokasi).
 */
export default function LocationMoveCreatePage() {
  const { query, get } = useQueryState();
  const { data, error, refetch } = useAdminPage<LocationMoveForm>("/admin/location-moves/create", { warehouse: query.warehouse, products: query.products });

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/location-moves" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Putaway & Pindah Rak
          </Link>
        }
        title="Putaway / Pindah Lokasi"
        summary="Pindahkan barang ke rak atau antar rak di satu gudang. Langsung berlaku saat disimpan."
      />
      {error ? (
        <ErrorState error={error} onRetry={() => refetch()} />
      ) : data ? (
        <LocationMoveFormView data={data} preset={{ from: get("from"), to: get("to"), product: get("product") }} />
      ) : (
        <PageSkeleton />
      )}
    </div>
  );
}
