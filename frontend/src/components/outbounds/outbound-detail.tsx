"use client";

import { MeasureSummary } from "@/components/domain/measure";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { ApprovalActions, ApprovalStatusBox } from "@/components/inbounds/approval";
import { longDate } from "@/components/inbounds/inbound-detail";
import { statusTone } from "@/components/inbounds/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Alert, ErrorState, Skeleton } from "@/components/ui/feedback";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDateTime, formatNumber, formatRupiah } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import { cn } from "@/lib/utils";
import type { OutboundBundleRow, OutboundRow, OutboundShow } from "./types";

/** Badge tahap dokumen (Outbound::stages), jatuh ke status bila tahap tidak dikirim. */
export function StageBadge({ outbound }: { outbound: Pick<OutboundRow, "stage_label" | "stage_variant" | "status_label" | "status_variant"> }) {
  return (
    <Badge tone={statusTone(outbound.stage_variant ?? outbound.status_variant)} dot>
      {outbound.stage_label ?? outbound.status_label}
    </Badge>
  );
}

/** Ringkasan di bawah judul: "d F Y · Penerima". */
export function outboundSubtitle(outbound: OutboundRow): string {
  return `${longDate(outbound.date)} · ${outbound.recipient ?? ""}`;
}

/** Halaman daftar asal dokumen: Pesanan untuk marketplace, Penjualan Manual untuk reguler. */
export function outboundBack(outbound: Pick<OutboundRow, "is_marketplace"> | undefined) {
  return outbound?.is_marketplace ? { href: "/orders", label: "Pesanan" } : { href: "/outbounds", label: "Penjualan Manual" };
}

/** Tombol dokumen barang keluar (kepala admin/outbounds/show.blade.php). */
export function OutboundActions({ outbound, onDeleted }: { outbound: OutboundRow; onDeleted?: () => void }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const router = useRouter();
  const action = useAdminAction({ followRedirect: false });
  const canApprove = can("outbounds.approve");

  if (!outbound.is_editable) return <ApprovalActions document={outbound} prefix="outbounds" />;

  const packingFlow = outbound.uses_packing_flow ?? outbound.is_marketplace;
  const needsScan = packingFlow && outbound.is_ready_to_post === false;
  // Penjualan Manual yang sudah lewat QC Kemas diproses di Serah Terima.
  const atHandover = packingFlow && !outbound.is_marketplace && outbound.is_draft;
  const canPack = !outbound.is_marketplace && !outbound.is_resi_verified && outbound.is_draft;

  const submit = async () => {
    if (canApprove) {
      const ok = await confirm({ title: "Setujui pengiriman ini?", description: "Stok berkurang sekarang dan dokumen tidak bisa dibatalkan.", confirmLabel: "Ya, setujui" });
      if (!ok) return;
    }
    action.mutate({ method: "POST", path: `/admin/outbounds/${outbound.id}/submit` });
  };

  const remove = async () => {
    const ok = await confirm({ title: "Hapus dokumen ini?", description: `Draft ${outbound.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (!ok) return;
    action.mutate(
      { method: "DELETE", path: `/admin/outbounds/${outbound.id}` },
      {
        onSuccess: (result) => {
          const target = typeof result.redirect === "string" ? result.redirect.replace(/\?.*$/, "") : "";
          // Gagal hapus dijawab back(): tetap di sini. Berhasil: ke daftar asal.
          if (target.endsWith("/admin/outbounds") || target.endsWith("/admin/orders")) {
            if (onDeleted) onDeleted();
            else router.push(outboundBack(outbound).href);
          }
        },
      },
    );
  };

  return (
    <>
      {needsScan ? (
        <Can ability="outbounds.scan">
          <Button asChild variant="primary">
            <Link href={`/outbounds/detail/scan?id=${outbound.id}`}>
              <Icons.scanBarcode /> Lanjutkan Scan
            </Link>
          </Button>
        </Can>
      ) : atHandover ? (
        <Can ability="outbounds.post">
          <Button asChild variant="primary">
            <Link href="/outbounds/handover">
              <Icons.truck /> Buka Serah Terima
            </Link>
          </Button>
        </Can>
      ) : can("outbounds.post") ? (
        <Button variant="primary" onClick={submit} loading={action.isPending && action.variables?.method === "POST"}>
          {canApprove ? <Icons.check /> : <Icons.clock />} {canApprove ? "Setujui & Kurangi Stok" : "Ajukan Persetujuan"}
        </Button>
      ) : null}
      {canPack ? (
        <Can ability="outbounds.scan">
          <Button asChild variant="secondary">
            <Link href={`/outbounds/marketplace?outbound=${outbound.id}`}>
              <Icons.scanBarcode /> Kemas di QC Kemas
            </Link>
          </Button>
        </Can>
      ) : null}
      <Can ability="outbounds.update">
        <Button asChild variant="secondary">
          <Link href={linkHref(`/admin/outbounds/${outbound.id}/edit`)}>
            <Icons.pencil /> Ubah
          </Link>
        </Button>
      </Can>
      {can("outbounds.delete") && !outbound.was_reversed ? (
        <Button variant="danger-outline" onClick={remove} loading={action.isPending && action.variables?.method === "DELETE"}>
          <Icons.trash /> Hapus
        </Button>
      ) : null}
    </>
  );
}

/** Kartu "Paket yang Dipesan": susunan disimpan saat dokumen dibentuk. */
export function BundlesCard({ bundles }: { bundles: OutboundBundleRow[] }) {
  if (!bundles.length) return null;
  return (
    <Card className="overflow-hidden">
      <CardHeader title="Paket yang Dipesan" description={`${bundles.length} paket · sudah dipecah menjadi baris barang di bawah`} />
      <ul className="divide-y divide-line">
        {bundles.map((bundle, index) => (
          <li key={bundle.id ?? index} className="px-4 py-3.5 sm:px-5">
            <div className="flex items-center gap-2">
              <Badge tone="dark">Paket</Badge>
              <p className="min-w-0 flex-1 truncate text-sm font-medium text-ink">{bundle.bundle?.name ?? "Paket sudah dihapus"}</p>
              {bundle.bundle ? <Sku value={bundle.bundle.sku} /> : null}
              <span className="shrink-0 text-sm font-semibold text-ink">×{bundle.quantity}</span>
            </div>
            <ul className="mt-3 space-y-1.5 border-l-2 border-stone-100 pl-4">
              {(bundle.composition ?? []).map((line) => (
                <li key={`${line.product_id}-${line.sku}`} className="flex items-center justify-between gap-3 text-xs">
                  <span className="min-w-0 truncate text-stone-600">
                    <span className="font-mono text-stone-400">{line.sku}</span> · {line.name}
                  </span>
                  <span className="shrink-0 text-stone-500">
                    {line.quantity} × {bundle.quantity} = <span className="font-semibold text-ink">{line.quantity * bundle.quantity}</span>
                  </span>
                </li>
              ))}
            </ul>
          </li>
        ))}
      </ul>
    </Card>
  );
}

/**
 * Isi detail barang keluar (penjualan manual maupun pengiriman pesanan):
 * dipakai di panel kanan daftar dan halaman /outbounds/detail?id=.
 */
export function OutboundDetail({ id, variant = "sheet", onDeleted }: { id: string | number; variant?: "sheet" | "page"; onDeleted?: () => void }) {
  const { data, isLoading, error, refetch } = useAdminPage<OutboundShow>(`/admin/outbounds/${id}`);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-4" aria-busy="true">
        <Skeleton className="h-24 w-full" />
        <Skeleton className="h-40 w-full" />
      </div>
    );
  }

  const outbound = data.outbound;
  const picks = (Array.isArray(data.pick_locations) ? {} : (data.pick_locations ?? {})) as Record<string, { label?: string; short?: number }>;
  const lotPicks = (Array.isArray(data.pick_lots) ? {} : (data.pick_lots ?? {})) as Record<string, { label?: string }>;
  const ready = outbound.is_ready_to_post === true;
  const total = outbound.total_quantity ?? outbound.items.reduce((sum, item) => sum + item.quantity, 0);
  const scanned = outbound.total_scanned ?? outbound.items.reduce((sum, item) => sum + item.scanned_quantity, 0);

  const reversed = outbound.was_reversed ? (
    <Alert tone="danger">
      Paket ini pernah diserahkan ke kurir lalu pesanannya dibatalkan pada {formatDateTime(outbound.reversed_at)}. Stoknya sudah dikembalikan. Dokumen disimpan sebagai jejak kartu stok.
    </Alert>
  ) : null;

  const verification = outbound.is_marketplace ? (
    <div className={cn("overflow-hidden rounded-[var(--radius-card)] border p-4 sm:p-5", ready ? "border-emerald-200 bg-emerald-50" : "border-line bg-white")}>
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div className="flex min-w-0 items-start gap-3">
          <span className={cn("inline-flex size-11 shrink-0 items-center justify-center rounded-xl", ready ? "bg-green-100 text-green-700" : "bg-stone-100 text-stone-700")}>
            {ready ? <Icons.circleCheck className="size-5" aria-hidden="true" /> : <Icons.shield className="size-5" aria-hidden="true" />}
          </span>
          <div className="min-w-0">
            <p className={cn("text-sm font-semibold", ready ? "text-emerald-800" : "text-ink")}>
              {outbound.is_posted ? "Terverifikasi & terkirim" : ready ? "Verifikasi selesai" : "Verifikasi scan belum selesai"}
            </p>
            <p className={cn("mt-0.5 text-xs", ready ? "text-emerald-700/80" : "text-stone-500")}>
              Pengiriman {outbound.marketplace ?? "marketplace"} · resi <span className="font-mono">{outbound.tracking_number}</span>
            </p>
          </div>
        </div>
        {outbound.is_editable ? (
          <Can ability="outbounds.scan">
            <Button asChild size="sm" variant="secondary">
              <Link href={`/outbounds/detail/scan?id=${outbound.id}`}>
                <Icons.scanBarcode /> Buka Panel Scan
              </Link>
            </Button>
          </Can>
        ) : null}
      </div>
      <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div className="flex items-start gap-2.5 rounded-xl bg-white/70 p-3 ring-1 ring-inset ring-stone-100">
          {outbound.is_resi_verified ? <Icons.circleCheck className="size-4 shrink-0 text-emerald-600" aria-hidden="true" /> : <Icons.circleX className="size-4 shrink-0 text-stone-300" aria-hidden="true" />}
          <div>
            <p className="text-xs font-medium text-ink">Scan resi</p>
            <p className="text-[11px] text-stone-500">{outbound.is_resi_verified ? `Terverifikasi ${formatDateTime(outbound.resi_verified_at)}` : "Belum discan"}</p>
          </div>
        </div>
        <div className="flex items-start gap-2.5 rounded-xl bg-white/70 p-3 ring-1 ring-inset ring-stone-100">
          {outbound.is_fully_scanned ? <Icons.circleCheck className="size-4 shrink-0 text-emerald-600" aria-hidden="true" /> : <Icons.circleX className="size-4 shrink-0 text-stone-300" aria-hidden="true" />}
          <div className="min-w-0 flex-1">
            <p className="text-xs font-medium text-ink">Scan barang</p>
            <p className="text-[11px] text-stone-500">
              {formatNumber(scanned)} dari {formatNumber(total)} unit discan
            </p>
            <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-stone-100" role="progressbar" aria-label="Progres scan barang" aria-valuemin={0} aria-valuemax={100} aria-valuenow={outbound.scan_percentage ?? 0}>
              <div className={cn("h-full rounded-full", outbound.is_fully_scanned ? "bg-emerald-500" : "bg-amber-500")} style={{ width: `${outbound.scan_percentage ?? 0}%` }} />
            </div>
          </div>
        </div>
      </div>
    </div>
  ) : null;

  const itemsCard = (
    <Card className="overflow-hidden">
      <CardHeader title="Baris Barang" description={`${formatNumber(outbound.items.length)} baris · total ${formatNumber(total)} unit`} />
      <ul className="divide-y divide-line">
        {outbound.items.map((item) => (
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
                <div className="mt-1">
                  <Sku value={item.product.sku} />
                </div>
              ) : null}
              <p className="mt-1 text-xs text-stone-500">
                <span className="sr-only">Catatan: </span>
                {item.note || "—"}
              </p>
              {picks[String(item.product_id)]?.label ? (
                <p className="mt-1 flex items-center gap-1 text-xs text-stone-600">
                  <Icons.mapPin className="size-3.5 shrink-0 text-stone-400" aria-hidden="true" /> Ambil: {picks[String(item.product_id)]?.label}
                </p>
              ) : null}
              {lotPicks[String(item.product_id)]?.label ? (
                <p className="mt-1 flex items-center gap-1 text-xs text-stone-600">
                  <Icons.tag className="size-3.5 shrink-0 text-stone-400" aria-hidden="true" /> Batch: <span className="font-mono">{lotPicks[String(item.product_id)]?.label}</span>
                </p>
              ) : null}
            </div>
            <div className="flex shrink-0 flex-col items-end gap-1 text-right">
              <p className="tabular">
                <span className="text-sm font-semibold text-ink">{formatNumber(item.quantity)}</span> <span className="text-xs text-stone-400">{item.product?.unit}</span>
              </p>
              {outbound.is_marketplace ? (
                <Badge tone={item.is_fully_scanned ? "success" : "neutral"} title="Unit yang sudah discan di QC Kemas dibanding jumlah yang harus dikirim.">
                  <span className="sr-only">Discan </span>
                  {item.scanned_quantity}/{item.quantity}
                </Badge>
              ) : null}
            </div>
          </li>
        ))}
      </ul>
    </Card>
  );

  const extraCards = (
    <>
      <MeasureSummary total={data.measure} title="Perkiraan berat kiriman" />
      {outbound.sale_amount !== null && outbound.sale_amount !== undefined ? (
        <Card>
          <CardHeader title="Total Harga Jual" />
          <CardBody>
            <p className="text-lg font-semibold tabular text-ink">{formatRupiah(outbound.sale_amount)}</p>
          </CardBody>
        </Card>
      ) : null}
      {outbound.note ? (
        <Card>
          <CardHeader title="Catatan" />
          <CardBody>
            <p className="whitespace-pre-line text-sm text-stone-600">{outbound.note}</p>
          </CardBody>
        </Card>
      ) : null}
    </>
  );

  const statusCard = (
    <Card>
      <CardHeader title="Status Dokumen" />
      <CardBody className="space-y-5">
        <ApprovalStatusBox document={outbound} />
        {outbound.is_editable && outbound.posting_blockers?.length ? (
          <ul className="space-y-2">
            {outbound.posting_blockers.map((blocker) => (
              <li key={blocker} className="flex items-start gap-2 text-xs text-stone-600">
                <Icons.warning className="mt-px size-3.5 shrink-0 text-amber-500" aria-hidden="true" />
                {blocker}
              </li>
            ))}
          </ul>
        ) : null}
        <dl className="space-y-3 border-t border-line pt-4 text-sm">
          {[
            ...(outbound.warehouse ? [["Gudang", outbound.warehouse.name, false]] : []),
            ["Jenis", outbound.is_marketplace ? (outbound.marketplace ?? "Marketplace") : "Reguler", false],
            ["Resi", outbound.tracking_number || "—", true],
            ["Dibuat oleh", outbound.user?.name ?? "—", false],
            ["Dibuat pada", formatDateTime(outbound.created_at), false],
          ].map(([label, value, mono]) => (
            <div key={String(label)} className="flex justify-between gap-4">
              <dt className="text-stone-500">{label}</dt>
              <dd className={cn("break-all text-right font-medium text-ink", mono && "font-mono text-xs")}>{value}</dd>
            </div>
          ))}
        </dl>
      </CardBody>
    </Card>
  );

  if (variant === "page") {
    return (
      <div className="space-y-5">
        {reversed}
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div className="space-y-5 lg:col-span-2">
            {verification}
            <BundlesCard bundles={outbound.bundles} />
            {itemsCard}
            {extraCards}
          </div>
          <div>{statusCard}</div>
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <StageBadge outbound={outbound} />
        <span className="text-sm text-stone-500">{outboundSubtitle(outbound)}</span>
      </div>
      <div className="flex flex-wrap gap-2">
        <OutboundActions outbound={outbound} onDeleted={onDeleted} />
      </div>
      {reversed}
      {verification}
      <BundlesCard bundles={outbound.bundles} />
      {itemsCard}
      {extraCards}
      {statusCard}
    </div>
  );
}
