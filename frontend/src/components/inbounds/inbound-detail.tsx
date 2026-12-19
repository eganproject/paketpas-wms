"use client";

import { MeasureSummary } from "@/components/domain/measure";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { ErrorState, Skeleton } from "@/components/ui/feedback";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import { CartonLabelMenu } from "@/components/cartons/carton-label-menu";
import { LotBadge } from "@/components/lots/lot-badge";
import { ApprovalActions, ApprovalStatusBox } from "./approval";
import { statusTone, type InboundRow, type InboundShow } from "./types";

/** Tanggal panjang seperti translatedFormat('d F Y'). */
export function longDate(value: string | null | undefined): string {
  if (!value) return "-";
  const d = new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00+07:00` : value);
  return Number.isNaN(d.getTime()) ? "-" : new Intl.DateTimeFormat("id-ID", { day: "2-digit", month: "long", year: "numeric", timeZone: "Asia/Jakarta" }).format(d);
}

export function InboundStatusBadge({ inbound }: { inbound: Pick<InboundRow, "status_label" | "status_variant"> }) {
  return (
    <Badge tone={statusTone(inbound.status_variant)} dot>
      {inbound.status_label}
    </Badge>
  );
}

/**
 * Tombol dokumen barang masuk (kepala admin/inbounds/show.blade.php).
 * `onDeleted` dipanggil setelah draft terhapus; tanpa itu halaman pindah ke daftar.
 */
export function InboundActions({ inbound, onDeleted }: { inbound: InboundRow; onDeleted?: () => void }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const router = useRouter();
  const action = useAdminAction({ followRedirect: false });
  const canApprove = can("inbounds.approve");

  if (!inbound.is_editable) return <ApprovalActions document={inbound} prefix="inbounds" />;

  const submit = async () => {
    if (canApprove) {
      const ok = await confirm({
        title: "Setujui barang masuk ini?",
        description: "Stok bertambah sekarang dan dokumen tidak bisa dibatalkan.",
        confirmLabel: "Ya, setujui",
      });
      if (!ok) return;
    }
    action.mutate({ method: "POST", path: `/admin/inbounds/${inbound.id}/submit` });
  };

  const remove = async () => {
    const ok = await confirm({ title: "Hapus dokumen ini?", description: `Draft ${inbound.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (!ok) return;
    action.mutate(
      { method: "DELETE", path: `/admin/inbounds/${inbound.id}` },
      {
        onSuccess: (result) => {
          // Gagal hapus dijawab back(): tetap di sini. Berhasil: ke daftar.
          if (typeof result.redirect === "string" && result.redirect.replace(/\?.*$/, "").endsWith("/admin/inbounds")) {
            if (onDeleted) onDeleted();
            else router.push("/inbounds");
          }
        },
      },
    );
  };

  return (
    <>
      <Can ability="inbounds.update">
        <Button asChild variant="secondary">
          <Link href={linkHref(`/admin/inbounds/${inbound.id}/edit`)}>
            <Icons.pencil /> Ubah
          </Link>
        </Button>
      </Can>
      <Can ability="inbounds.post">
        <Button variant="primary" onClick={submit} loading={action.isPending && action.variables?.method === "POST"}>
          {canApprove ? <Icons.check /> : <Icons.clock />} {canApprove ? "Setujui & Tambah Stok" : "Ajukan Persetujuan"}
        </Button>
      </Can>
      <Can ability="inbounds.delete">
        <Button variant="danger-outline" onClick={remove} loading={action.isPending && action.variables?.method === "DELETE"}>
          <Icons.trash /> Hapus
        </Button>
      </Can>
    </>
  );
}

/** Ringkasan di bawah judul: "d F Y · Pemasok". */
export function inboundSubtitle(inbound: InboundRow): string {
  return `${longDate(inbound.date)} · ${inbound.supplier?.name || "Tanpa pemasok"}`;
}

/**
 * Isi detail barang masuk: dipakai di panel kanan daftar dan di halaman
 * penuh /inbounds/detail?id=.
 */
export function InboundDetail({ id, variant = "sheet", onDeleted }: { id: string | number; variant?: "sheet" | "page"; onDeleted?: () => void }) {
  const { data, isLoading, error, refetch } = useAdminPage<InboundShow>(`/admin/inbounds/${id}`);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-4" aria-busy="true">
        <Skeleton className="h-24 w-full" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }

  const inbound = data.inbound;
  const total = inbound.total_quantity ?? inbound.items.reduce((sum, item) => sum + item.quantity, 0);

  const itemsCard = (
    <Card className="overflow-hidden">
      <CardHeader title="Baris Barang" description={`${formatNumber(inbound.items.length)} baris · total ${formatNumber(total)} unit`} />
      <ul className="divide-y divide-line">
        {inbound.items.map((item) => (
          <li key={item.id} className="flex items-start justify-between gap-3 px-4 py-3 sm:px-5">
            <div className="min-w-0">
              {item.product ? (
                <Link href={linkHref(`/admin/products/${item.product.id}`)} className="text-sm font-medium text-ink underline-offset-4 hover:underline">
                  {item.product.name}
                </Link>
              ) : (
                <span className="text-sm text-stone-500">Barang terhapus</span>
              )}
              {item.product ? (
                <div className="mt-1 flex flex-wrap items-center gap-1.5">
                  <Sku value={item.product.sku} />
                  {item.location ? (
                    <Link
                      href={`/locations/detail?id=${item.location.id}`}
                      className="inline-flex items-center gap-1 rounded-md bg-amber-50 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-amber-800 ring-1 ring-inset ring-amber-200"
                      title="Lokasi rak tujuan"
                    >
                      <Icons.mapPin className="size-3" aria-hidden="true" /> {item.location.code}
                    </Link>
                  ) : null}
                  {item.lot_code ? <LotBadge code={item.lot_code} expiry={item.expiry_date} /> : null}
                </div>
              ) : null}
              <p className="mt-1 text-xs text-stone-500">
                <span className="sr-only">Catatan: </span>
                {item.note || "—"}
              </p>
            </div>
            <div className="shrink-0 text-right">
              <p className="tabular">
                <span className="text-sm font-semibold text-ink">{formatNumber(item.quantity)}</span>{" "}
                <span className="text-xs text-stone-400">{item.product?.unit}</span>
              </p>
              {item.carton_quantity ? (
                <p className="text-[11px] text-stone-500">
                  {formatNumber(item.carton_quantity)} koli × {formatNumber(item.units_per_carton ?? 0)}
                  {item.loose_quantity ? ` + ${formatNumber(item.loose_quantity)} lepas` : ""}
                </p>
              ) : null}
              {item.damaged_quantity > 0 ? (
                <p className="text-[11px] text-red-600">
                  {formatNumber(item.damaged_quantity)} rusak · {formatNumber(item.good_quantity)} layak jual
                </p>
              ) : null}
            </div>
          </li>
        ))}
      </ul>
    </Card>
  );

  const cartonCount = inbound.cartons_count ?? 0;
  const plannedCartons = inbound.items.reduce((sum, item) => sum + (item.carton_quantity ?? 0), 0);
  const cartonCard =
    cartonCount > 0 || plannedCartons > 0 ? (
      <Card>
        <CardHeader
          title="Koli"
          description={
            cartonCount > 0
              ? `${formatNumber(cartonCount)} koli dengan kode QR sendiri. Cetak labelnya lalu tempel di setiap koli.`
              : `${formatNumber(plannedCartons)} koli. Kode QR tiap koli dibuat setelah penerimaan ini disetujui.`
          }
        />
        {cartonCount > 0 ? (
          <CardBody className="flex flex-wrap gap-2">
            <CartonLabelMenu query={{ inbound: inbound.id }} />
            <Button asChild variant="ghost">
              <Link href={`/cartons?inbound=${inbound.id}`}>
                <Icons.list /> Lihat Daftar Koli
              </Link>
            </Button>
          </CardBody>
        ) : null}
      </Card>
    ) : null;

  const measureCard = <MeasureSummary total={data.measure} hint="Koli utuh memakai berat & ukuran koli, sisanya per satuan." />;

  const noteCard = inbound.note ? (
    <Card>
      <CardHeader title="Catatan" />
      <CardBody>
        <p className="whitespace-pre-line text-sm text-stone-600">{inbound.note}</p>
      </CardBody>
    </Card>
  ) : null;

  const statusCard = (
    <Card>
      <CardHeader title="Status Dokumen" />
      <CardBody className="space-y-5">
        <ApprovalStatusBox document={inbound} />
        <dl className="space-y-3 text-sm">
          {[
            ...(inbound.warehouse ? [["Gudang", inbound.warehouse.name]] : []),
            ["Pemasok", inbound.supplier?.name ?? "—"],
            ["Tanggal", formatDate(inbound.date)],
            ["Referensi", inbound.reference || "—"],
            ["Dibuat oleh", inbound.user?.name ?? "—"],
            ["Dibuat pada", formatDateTime(inbound.created_at)],
          ].map(([label, value]) => (
            <div key={label} className="flex justify-between gap-4">
              <dt className="text-stone-500">{label}</dt>
              <dd className="text-right font-medium text-ink">{value}</dd>
            </div>
          ))}
        </dl>
      </CardBody>
    </Card>
  );

  if (variant === "page") {
    return (
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div className="space-y-5 lg:col-span-2">
          {itemsCard}
          {measureCard}
          {noteCard}
        </div>
        <div className="space-y-5">
          {cartonCard}
          {statusCard}
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <InboundStatusBadge inbound={inbound} />
        <span className="text-sm text-stone-500">{inboundSubtitle(inbound)}</span>
      </div>
      <div className="flex flex-wrap gap-2">
        <InboundActions inbound={inbound} onDeleted={onDeleted} />
      </div>
      {itemsCard}
      {measureCard}
      {cartonCard}
      {noteCard}
      {statusCard}
    </div>
  );
}
