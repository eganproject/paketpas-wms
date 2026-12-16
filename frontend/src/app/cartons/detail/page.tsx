"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { CartonLabelMenu } from "@/components/cartons/carton-label-menu";
import { cartonProductName, type CartonShow } from "@/components/cartons/types";
import { Sku } from "@/components/domain/product";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";

/**
 * Halaman hasil scan QR koli: asal koli (pemasok, dokumen penerimaan,
 * tanggal masuk, penerima), isinya, statusnya, dan riwayat perjalanannya.
 */
export default function CartonDetailPage() {
  const { id } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<CartonShow>(id ? `/admin/cartons/${id}` : null);
  const action = useAdminAction();
  const confirm = useConfirm();

  if (!id) return <EmptyState title="Koli tidak dipilih" description="Scan QR koli atau buka dari daftar Koli." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;

  const carton = data?.carton;
  const unit = carton?.product?.unit ?? "pcs";
  const inbound = carton?.inbound;

  const toggle = async () => {
    if (!carton) return;
    const opening = carton.is_sealed;
    const ok = await confirm({
      title: opening ? "Tandai koli ini sudah dibuka?" : "Tandai koli ini utuh lagi?",
      description: opening
        ? "Dipakai saat isi koli mulai diambil satuan. Stok tidak berubah karena stok sudah dihitung per satuan sejak penerimaan."
        : "Pakai bila koli tadi salah ditandai dibuka.",
      confirmLabel: opening ? "Ya, sudah dibuka" : "Ya, masih utuh",
    });
    if (!ok) return;
    action.mutate({ method: "POST", path: `/admin/cartons/${carton.id}/${opening ? "open" : "reseal"}` }, { onSuccess: () => refetch() });
  };

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/cartons" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" /> Koli
          </Link>
        }
        title={
          carton ? (
            <span className="inline-flex flex-wrap items-center gap-2">
              <span className="font-mono">{carton.code}</span>
              <Badge tone={carton.is_sealed ? "success" : "neutral"} dot>
                {carton.status_label}
              </Badge>
            </span>
          ) : (
            "Memuat…"
          )
        }
        summary={carton ? `Koli ${carton.sequence} dari ${carton.sequence_total} · ${cartonProductName(carton)}` : null}
        actions={
          carton ? (
            <>
              <CartonLabelMenu query={{ ids: [carton.id] }} label="Cetak Ulang Label" />
              <Can ability="inbounds.create">
                <Button variant={carton.is_sealed ? "primary" : "secondary"} onClick={toggle} loading={action.isPending}>
                  {carton.is_sealed ? <Icons.packageOpen /> : <Icons.undo />} {carton.is_sealed ? "Tandai Dibuka" : "Tandai Utuh"}
                </Button>
              </Can>
            </>
          ) : null
        }
      />

      {isLoading || !carton ? (
        <div className="space-y-4" aria-busy="true">
          <Skeleton className="h-32 w-full" />
          <Skeleton className="h-48 w-full" />
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div className="space-y-5 lg:col-span-2">
            <Card>
              <CardHeader title="Isi Koli" />
              <CardBody className="flex flex-wrap items-start justify-between gap-4">
                <div className="min-w-0">
                  {carton.product ? (
                    <Link href={linkHref(`/admin/products/${carton.product.id}`)} className="text-base font-semibold text-ink underline-offset-4 hover:underline">
                      {cartonProductName(carton)}
                    </Link>
                  ) : (
                    <span className="text-stone-500">Barang terhapus</span>
                  )}
                  {carton.product ? (
                    <div className="mt-1">
                      <Sku value={carton.product.sku} />
                    </div>
                  ) : null}
                </div>
                <p className="text-right">
                  <span className="text-3xl font-semibold tabular text-ink">{formatNumber(carton.quantity)}</span> <span className="text-sm text-stone-500">{unit}</span>
                </p>
              </CardBody>
            </Card>

            <Card className="overflow-hidden">
              <CardHeader title="Riwayat Koli" description="Perjalanan koli ini dari penerimaan sampai sekarang." />
              <ol className="divide-y divide-line">
                {(carton.events ?? [])
                  .slice()
                  .reverse()
                  .map((event) => (
                    <li key={event.id} className="flex items-start justify-between gap-3 px-4 py-3 sm:px-5">
                      <div className="min-w-0">
                        <p className="text-sm font-medium text-ink">{event.type_label}</p>
                        {event.note ? <p className="mt-0.5 text-xs text-stone-500">{event.note}</p> : null}
                      </div>
                      <div className="shrink-0 text-right text-xs text-stone-500">
                        <p>{formatDateTime(event.created_at)}</p>
                        <p>{event.user?.name ?? "Sistem"}</p>
                      </div>
                    </li>
                  ))}
              </ol>
            </Card>
          </div>

          <Card>
            <CardHeader title="Asal Koli" />
            <CardBody>
              <dl className="space-y-3 text-sm">
                {[
                  ["Posisi sekarang", carton.warehouse?.name ?? "—"],
                  ["Pemasok", inbound?.supplier?.name ?? "—"],
                  [
                    "Penerimaan",
                    inbound ? (
                      <Link key="in" href={linkHref(`/admin/inbounds/${inbound.id}`)} className="font-mono underline underline-offset-4">
                        {inbound.code}
                      </Link>
                    ) : (
                      "—"
                    ),
                  ],
                  ["Tanggal masuk", inbound ? formatDate(inbound.date) : "—"],
                  ["Referensi", inbound?.reference || "—"],
                  ["Dicatat oleh", inbound?.user?.name ?? "—"],
                  ["Disetujui oleh", inbound?.approver?.name ?? "—"],
                  ["Disetujui pada", formatDateTime(inbound?.approved_at ?? inbound?.posted_at ?? null)],
                  [
                    "Koli di penerimaan ini",
                    carton.inbound_item
                      ? `${formatNumber(carton.inbound_item.carton_quantity)} koli × ${formatNumber(carton.inbound_item.units_per_carton ?? 0)}${carton.inbound_item.loose_quantity ? ` + ${formatNumber(carton.inbound_item.loose_quantity)} lepas` : ""}`
                      : "—",
                  ],
                  ["Dibuka", carton.opened_at ? formatDateTime(carton.opened_at) : "Belum"],
                  ["Label dicetak", carton.labels_printed_at ? formatDateTime(carton.labels_printed_at) : "Belum"],
                ].map(([label, value]) => (
                  <div key={String(label)} className="flex justify-between gap-4">
                    <dt className="text-stone-500">{label}</dt>
                    <dd className="text-right font-medium text-ink">{value}</dd>
                  </div>
                ))}
              </dl>
            </CardBody>
          </Card>
        </div>
      )}
    </div>
  );
}
