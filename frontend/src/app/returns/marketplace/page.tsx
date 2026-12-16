"use client";

import { BackLink, useDocumentPage } from "@/components/adjustments/shared";
import { ReturnStation, type PendingReturn } from "@/components/returns/return-station";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";

interface StationData {
  reasons: string[];
  pending: PendingReturn[];
}

export default function ReturnStationPage() {
  // Isi pending tidak dimuat ulang saat jendela kembali difokus: stasiun bekerja dari keadaan lokal.
  const { data, error, refetch } = useDocumentPage<StationData>("/admin/returns/marketplace", undefined, { refetchOnWindowFocus: false });

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/returns" label="Penerimaan Retur" />}
        title="Stasiun Retur"
        summary="Scan resi paket retur, periksa kondisi tiap barang, lalu terima. Barang layak kembali ke stok."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <ReturnStation reasons={data.reasons} pending={data.pending} /> : <PageSkeleton />}
    </div>
  );
}
