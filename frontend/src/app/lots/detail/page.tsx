"use client";

import Link from "next/link";
import { useState } from "react";
import { Sku } from "@/components/domain/product";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { LotModal } from "@/components/lots/lot-modal";
import { daysLabel, expiryTone, type LotShow } from "@/components/lots/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";

/** Satu batch dan kartu stoknya (LotController::show). */
export default function LotDetailPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useAdminPage<LotShow>(id ? `/admin/lots/${id}` : null, {});
  const [editing, setEditing] = useState(false);
  const lot = data?.lot;

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!lot) return <PageSkeleton />;

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/lots" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Batch & Kedaluwarsa
          </Link>
        }
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono">{lot.lot_code}</span>
            <Badge tone={expiryTone(lot.expiry_status)}>{lot.expiry_status_label}</Badge>
          </span>
        }
        summary={[lot.product?.name, lot.warehouse?.name].filter(Boolean).join(" · ")}
        actions={
          <>
            {lot.stock > 0 ? (
              <Can ability="disposals.create">
                <Button asChild variant="secondary">
                  <Link href={`/disposals/create?bucket=good&action=ditandai_rusak&product=${lot.product_id}&lot=${lot.id}`}>
                    <Icons.warning /> Pindahkan ke Karantina
                  </Link>
                </Button>
              </Can>
            ) : null}
            <Can ability="lots.manage">
              <Button variant="ghost" onClick={() => setEditing(true)}>
                <Icons.pencil /> Ubah
              </Button>
            </Can>
          </>
        }
      />

      <StatGrid>
        <StatCard label="Layak jual" value={formatNumber(lot.stock)} hint={lot.product?.unit} icon={<Icons.boxes />} />
        <StatCard label="Karantina" tone={lot.damaged_stock > 0 ? "danger" : "neutral"} value={formatNumber(lot.damaged_stock)} icon={<Icons.warning />} />
        <StatCard
          label="Kedaluwarsa"
          tone={expiryTone(lot.expiry_status) === "neutral" ? "neutral" : expiryTone(lot.expiry_status)}
          value={lot.expiry_date ? formatDate(lot.expiry_date) : "—"}
          hint={lot.expiry_date ? daysLabel(lot.days_to_expiry) : "Tanpa tanggal"}
          icon={<Icons.calendar />}
        />
      </StatGrid>

      <Card>
        <dl className="grid grid-cols-2 gap-4 p-4 text-sm sm:grid-cols-4 sm:p-5">
          <div>
            <dt className="text-xs text-stone-500">Barang</dt>
            <dd className="mt-0.5">{lot.product ? <Sku value={lot.product.sku} /> : "—"}</dd>
          </div>
          <div>
            <dt className="text-xs text-stone-500">Tanggal masuk</dt>
            <dd className="mt-0.5 tabular">{formatDate(lot.received_at)}</dd>
          </div>
          <div>
            <dt className="text-xs text-stone-500">Dokumen asal</dt>
            <dd className="mt-0.5 font-mono text-xs">
              {data.source_url ? (
                <Link href={linkHref(data.source_url)} className="underline-offset-2 hover:underline">
                  {data.source_code}
                </Link>
              ) : (
                data.source_code ?? "—"
              )}
            </dd>
          </div>
          <div>
            <dt className="text-xs text-stone-500">Gudang</dt>
            <dd className="mt-0.5">{lot.warehouse?.name ?? "—"}</dd>
          </div>
        </dl>
      </Card>

      <Card className="overflow-hidden">
        <CardHeader title="Kartu Stok Batch" description="100 perubahan terakhir pada batch ini." />
        {data.movements.length === 0 ? (
          <EmptyState icon={Icons.history} title="Belum ada riwayat" />
        ) : (
          <ul className="divide-y divide-line">
            {data.movements.map((m) => (
              <li key={m.id} className="flex items-start justify-between gap-3 px-4 py-3 sm:px-5">
                <div className="min-w-0">
                  <p className="text-sm text-ink">
                    {m.description}
                    {m.bucket === "damaged" ? <Badge tone="danger" className="ml-1.5">Karantina</Badge> : null}
                  </p>
                  <p className="mt-0.5 text-xs text-stone-500">
                    {m.reference_url ? (
                      <Link href={linkHref(m.reference_url)} className="font-mono underline-offset-2 hover:underline">
                        {m.reference_code}
                      </Link>
                    ) : null}
                    {m.reference_url ? " · " : null}
                    {m.user ? `${m.user.name} · ` : ""}
                    {formatDateTime(m.created_at)}
                  </p>
                </div>
                <div className="shrink-0 text-right tabular">
                  <p className={m.quantity > 0 ? "text-sm font-semibold text-emerald-600" : "text-sm font-semibold text-red-600"}>
                    {m.quantity > 0 ? "+" : ""}
                    {formatNumber(m.quantity)}
                  </p>
                  <p className="text-[11px] text-stone-400">sisa {formatNumber(m.balance_after)}</p>
                </div>
              </li>
            ))}
          </ul>
        )}
      </Card>

      {editing ? <LotModal lot={lot} onClose={() => setEditing(false)} /> : null}
    </div>
  );
}
