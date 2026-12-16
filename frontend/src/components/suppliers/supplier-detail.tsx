"use client";

import Link from "next/link";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { InboundStatusBadge } from "@/components/inbounds/inbound-detail";
import { Badge } from "@/components/ui/badge";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDate, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { ReturnSummary, SupplierRow, SupplierShow } from "./types";

export function SupplierStatusBadge({ supplier }: { supplier: Pick<SupplierRow, "is_active"> }) {
  return (
    <Badge tone={supplier.is_active ? "success" : "danger"} dot>
      {supplier.is_active ? "Aktif" : "Nonaktif"}
    </Badge>
  );
}

/** Ringkasan retur ke pemasok (blok "Retur ke Pemasok" di suppliers/show.blade.php). */
function ReturnStats({ supplierId, summary, compact }: { supplierId: number; summary: ReturnSummary; compact: boolean }) {
  return (
    <section aria-labelledby="supplier-returns" className="space-y-3">
      <div className="flex items-center justify-between gap-3">
        <h2 id="supplier-returns" className="text-sm font-semibold text-ink">
          Retur ke Pemasok
        </h2>
        <Link href={`/disposals?tab=pemasok&supplier_id=${supplierId}&return_status=all`} className="text-xs font-medium text-stone-600 underline-offset-4 hover:underline">
          Lihat semua retur
        </Link>
      </div>
      <StatGrid className={compact ? "lg:grid-cols-2" : undefined}>
        <StatCard
          label="Retur Berjalan"
          value={formatNumber(summary.open)}
          icon={<Icons.truck />}
          tone={summary.late > 0 ? "warning" : "neutral"}
          hint={`${formatNumber(summary.waiting)} unit masih ditunggu${summary.late > 0 ? ` · ${summary.late} terlambat` : ""}`}
          href={`/disposals?tab=pemasok&supplier_id=${supplierId}`}
        />
        <StatCard label="Unit Dikirim" value={formatNumber(summary.sent)} icon={<Icons.send />} hint={`${formatNumber(summary.replaced)} sudah diganti`} />
        <StatCard
          label="Rata-rata Penggantian"
          value={summary.average_days !== null ? `${String(summary.average_days).replace(".", ",")} hari` : "—"}
          icon={<Icons.clock />}
          hint="Dari retur yang sudah selesai: hari dari barang dikirim sampai returnya selesai."
        />
        <StatCard
          label="Ditolak Pemasok"
          value={summary.rejected_rate !== null ? `${summary.rejected_rate}%` : "—"}
          icon={<Icons.circleX />}
          hint={`${formatNumber(summary.rejected)} unit ditolak, dari unit yang sudah diputuskan pemasok`}
        />
      </StatGrid>
    </section>
  );
}

/**
 * Isi detail pemasok: kontak, ringkasan retur, dan riwayat penerimaan.
 * Dipakai di panel kanan daftar pemasok dan halaman /suppliers/detail?id=.
 */
export function SupplierDetail({ id, variant = "sheet" }: { id: string | number; variant?: "sheet" | "page" }) {
  const [page, setPage] = useState(1);
  const { data, isLoading, error, refetch } = useAdminPage<SupplierShow>(`/admin/suppliers/${id}`, page > 1 ? { page } : undefined);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-4" aria-busy="true">
        <Skeleton className="h-24 w-full" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }

  const { supplier, inbounds, returnSummary } = data;
  const contactRows: Array<[string, string, typeof Icons.user]> = [
    ["Nama kontak", supplier.contact_name || "—", Icons.user],
    ["Telepon", supplier.phone || "—", Icons.phone],
    ["Email", supplier.email || "—", Icons.send],
  ];

  const contact = (
    <Card>
      <CardHeader title="Informasi Kontak" />
      <CardBody>
        <dl className="space-y-4 text-sm">
          {contactRows.map(([label, value, Icon]) => (
            <div key={label} className="flex items-start justify-between gap-4">
              <dt className="flex items-center gap-2 text-stone-500">
                <Icon className="size-4 text-stone-300" aria-hidden="true" /> {label}
              </dt>
              <dd className="break-all text-right font-medium text-ink">
                {label === "Telepon" && supplier.phone ? (
                  <a href={`tel:${supplier.phone}`} className="underline-offset-4 hover:underline">
                    {value}
                  </a>
                ) : label === "Email" && supplier.email ? (
                  <a href={`mailto:${supplier.email}`} className="underline-offset-4 hover:underline">
                    {value}
                  </a>
                ) : (
                  value
                )}
              </dd>
            </div>
          ))}
          {supplier.address ? (
            <div className="border-t border-line pt-4">
              <dt className="text-stone-500">Alamat</dt>
              <dd className="mt-1 whitespace-pre-line text-sm text-stone-800">{supplier.address}</dd>
            </div>
          ) : null}
          {supplier.note ? (
            <div className="border-t border-line pt-4">
              <dt className="text-stone-500">Catatan</dt>
              <dd className="mt-1 whitespace-pre-line text-sm text-stone-800">{supplier.note}</dd>
            </div>
          ) : null}
          <div className="flex items-center justify-between gap-4 border-t border-line pt-4">
            <dt className="text-stone-500">Status</dt>
            <dd>
              <SupplierStatusBadge supplier={supplier} />
            </dd>
          </div>
        </dl>
      </CardBody>
    </Card>
  );

  const history = (
    <Card className="overflow-hidden">
      <CardHeader title="Riwayat Penerimaan Barang" description="Dokumen penerimaan dari pemasok ini" />
      {inbounds.data.length === 0 ? (
        <EmptyState icon={Icons.packageOpen} title="Belum ada dokumen" description="Dokumen penerimaan barang dari pemasok ini akan muncul di sini." />
      ) : (
        <ul className="divide-y divide-line">
          {inbounds.data.map((inbound) => (
            <li key={inbound.id}>
              <Link href={linkHref(`/admin/inbounds/${inbound.id}`)} className="flex items-center gap-3 px-4 py-3 transition-colors hover:bg-stone-50 sm:px-5">
                <div className="min-w-0 flex-1">
                  <p className="font-mono text-sm font-medium text-ink">{inbound.code}</p>
                  <p className="text-xs text-stone-400">{formatDate(inbound.date)}</p>
                </div>
                <p className="shrink-0 text-sm font-semibold tabular text-ink">{formatNumber(inbound.total_quantity ?? inbound.items_sum_quantity)} unit</p>
                <InboundStatusBadge inbound={inbound} />
              </Link>
            </li>
          ))}
        </ul>
      )}
      <Pagination meta={inbounds.meta} onPageChange={setPage} label="dokumen" />
    </Card>
  );

  const returns = returnSummary && returnSummary.sent > 0 ? <ReturnStats supplierId={supplier.id} summary={returnSummary} compact={variant === "sheet"} /> : null;

  if (variant === "page") {
    return (
      <div className="space-y-5">
        {returns}
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div>{contact}</div>
          <div className="lg:col-span-2">{history}</div>
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      {returns}
      {contact}
      {history}
    </div>
  );
}
