"use client";

import Link from "next/link";
import { Sku } from "@/components/domain/product";
import { Icons } from "@/components/icons";
import type { LocationMoveItem, LocationMoveRow } from "@/components/locations/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import { Can } from "@/components/session";

interface MoveShow {
  move: LocationMoveRow & { items: LocationMoveItem[] };
}

/** Satu dokumen putaway / pindah rak (LocationMoveController::show). */
export default function LocationMoveDetailPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useAdminPage<MoveShow>(id ? `/admin/location-moves/${id}` : null);

  if (!id) {
    return <EmptyState title="Dokumen tidak dipilih" description="Buka dokumen dari riwayat Putaway & Pindah Rak." />;
  }

  const move = data?.move;
  const total = move ? move.items.reduce((sum, item) => sum + item.quantity, 0) : 0;

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/location-moves?tab=riwayat" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Putaway & Pindah Rak
          </Link>
        }
        title={
          move ? (
            <span className="inline-flex flex-wrap items-center gap-2">
              <span className="font-mono">{move.code}</span> <Badge tone={move.kind === "putaway" ? "info" : "neutral"}>{move.kind_label}</Badge>
            </span>
          ) : (
            "Memuat…"
          )
        }
        summary={move?.warehouse?.name ?? null}
        actions={
          <Can ability="location-moves.create">
            <Button asChild variant="secondary">
              <Link href={move ? `/location-moves/create?warehouse=${move.warehouse_id}` : "/location-moves/create"}>
                <Icons.plus /> Pindah lagi
              </Link>
            </Button>
          </Can>
        }
      />
      {error ? (
        <ErrorState error={error} onRetry={() => refetch()} />
      ) : !move ? (
        <PageSkeleton />
      ) : (
        <>
          <Card>
            <CardHeader title="Informasi Dokumen" />
            <CardBody>
              <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <Info label="Gudang">{move.warehouse?.name ?? "-"}</Info>
                <Info label="Jenis">{move.kind_label}</Info>
                <Info label="Dicatat oleh">
                  {move.user?.name ?? "-"}
                  {move.created_at ? <span className="text-stone-500"> · {formatDateTime(move.created_at)}</span> : null}
                </Info>
                {move.note ? (
                  <Info label="Catatan" className="sm:col-span-2">
                    <span className="whitespace-pre-line">{move.note}</span>
                  </Info>
                ) : null}
              </dl>
            </CardBody>
          </Card>
          <Card className="overflow-hidden">
            <CardHeader title="Barang" description={`${formatNumber(move.items.length)} baris · ${formatNumber(total)} unit`} />
            <ul className="divide-y divide-line">
              {move.items.map((item) => (
                <li key={item.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
                  <div className="min-w-0">
                    {item.product ? (
                      <Link href={`/products/detail?id=${item.product.id}`} className="block truncate text-sm font-medium text-ink underline-offset-4 hover:underline">
                        {item.product.name}
                      </Link>
                    ) : (
                      <span className="text-sm text-stone-500">Barang terhapus</span>
                    )}
                    {item.product ? <Sku value={item.product.sku} /> : null}
                    <p className="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
                      <LocationChip location={item.from_location} empty="Belum ditempatkan" />
                      <Icons.arrowRight className="size-3.5 text-stone-400" aria-label="ke" />
                      <LocationChip location={item.to_location} empty="-" />
                      {item.bucket === "damaged" ? <Badge tone="danger">Karantina</Badge> : null}
                    </p>
                  </div>
                  <p className="tabular text-sm font-semibold text-ink">
                    {formatNumber(item.quantity)} <span className="font-normal text-stone-500">{item.product?.unit ?? ""}</span>
                  </p>
                </li>
              ))}
            </ul>
          </Card>
        </>
      )}
    </div>
  );
}

function LocationChip({ location, empty }: { location: { id: number; code: string } | null; empty: string }) {
  if (!location) return <span className="text-stone-500">{empty}</span>;
  return (
    <Link href={`/locations/detail?id=${location.id}`} className="rounded-md bg-stone-50 px-1.5 py-0.5 font-mono font-medium text-ink ring-1 ring-inset ring-line hover:bg-stone-100">
      {location.code}
    </Link>
  );
}

function Info({ label, children, className }: { label: string; children: React.ReactNode; className?: string }) {
  return (
    <div className={className}>
      <dt className="text-xs text-stone-500">{label}</dt>
      <dd className="mt-0.5 text-ink">{children}</dd>
    </div>
  );
}
