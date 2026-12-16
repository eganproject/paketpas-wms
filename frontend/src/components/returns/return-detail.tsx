"use client";

/** Detail penerimaan retur (admin/returns/show), dipakai di panel kanan dan halaman penuh. */

import Link from "next/link";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { ApprovalActions, ApprovalStatus, Blockers, InfoRow, toneFromVariant } from "@/components/adjustments/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Input, Select } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import { FOREIGN_STATUSES, type ReturnReceipt } from "./types";

export interface ReturnShow {
  return: ReturnReceipt;
  neverShipped: string | null;
}

export function useReturn(id: string | null) {
  return useAdminPage<ReturnShow>(id ? `/admin/returns/${id}` : null);
}

export function returnSubtitle(r: ReturnReceipt) {
  return `${formatDate(r.date)} · ${r.sender}`;
}

export function ReturnActions({ doc }: { doc: ReturnReceipt }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const submit = useAdminAction({ followRedirect: false });
  const remove = useAdminAction();

  if (!doc.is_editable) return <ApprovalActions doc={doc} prefix="returns" />;

  const approver = can("returns.approve");
  const needsScan = doc.requires_resi_scan && !doc.is_resi_verified;

  const onSubmit = async () => {
    if (approver) {
      const ok = await confirm({ title: "Setujui penerimaan retur ini?", description: "Stok bertambah sekarang dan dokumen tidak bisa dibatalkan.", confirmLabel: "Ya, setujui" });
      if (!ok) return;
    }
    submit.mutate({ method: "POST", path: `/admin/returns/${doc.id}/submit` });
  };

  const onDelete = async () => {
    const ok = await confirm({ title: "Hapus dokumen retur ini?", description: `Draft ${doc.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/returns/${doc.id}` });
  };

  return (
    <>
      {needsScan ? (
        <Can ability="returns.scan">
          <Button asChild>
            <Link href={`/returns/detail/scan?id=${doc.id}`}>
              <Icons.search /> Scan Resi Retur
            </Link>
          </Button>
        </Can>
      ) : can("returns.post") ? (
        <Button onClick={onSubmit} loading={submit.isPending}>
          {approver ? <Icons.check /> : <Icons.clock />}
          {approver ? "Setujui & Tambah Stok" : "Ajukan Persetujuan"}
        </Button>
      ) : null}
      <Can ability="returns.update">
        <Button asChild variant="secondary">
          <Link href={`/returns/detail/edit?id=${doc.id}`}>
            <Icons.pencil /> Ubah
          </Link>
        </Button>
      </Can>
      <Can ability="returns.delete">
        <Button variant="danger-outline" onClick={onDelete} loading={remove.isPending}>
          <Icons.trash /> Hapus
        </Button>
      </Can>
    </>
  );
}

function ForeignFollowup({ doc }: { doc: ReturnReceipt }) {
  const [status, setStatus] = useState(doc.foreign_status ?? "open");
  const [note, setNote] = useState(doc.foreign_note ?? "");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const action = useAdminAction({ followRedirect: false, onError: (e) => setErrors(e.errors ?? {}) });

  return (
    <form
      className="space-y-3"
      onSubmit={(e) => {
        e.preventDefault();
        setErrors({});
        action.mutate({ method: "PUT", path: `/admin/returns/${doc.id}/foreign-followup`, body: { foreign_status: status, foreign_note: note || null } });
      }}
    >
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <label className="block text-xs text-stone-500">
          Tindak lanjut
          <Select value={status} onChange={(e) => setStatus(e.target.value)} options={FOREIGN_STATUSES} className="mt-1" aria-invalid={errors.foreign_status ? true : undefined} />
          {errors.foreign_status ? <span className="mt-1 block font-medium text-red-600">{errors.foreign_status[0]}</span> : null}
        </label>
        <label className="block text-xs text-stone-500 sm:col-span-2">
          Catatan
          <Input value={note} maxLength={1000} onChange={(e) => setNote(e.target.value)} placeholder="mis. Klaim TikTok no. 123, barang dikembalikan ke kurir" className="mt-1" aria-invalid={errors.foreign_note ? true : undefined} />
          {errors.foreign_note ? <span className="mt-1 block font-medium text-red-600">{errors.foreign_note[0]}</span> : null}
        </label>
      </div>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-[11px] text-stone-400">{doc.foreign_updated_at ? `Terakhir diubah ${formatDateTime(doc.foreign_updated_at)}` : null}</p>
        <Button type="submit" variant="secondary" size="sm" loading={action.isPending}>
          <Icons.check /> Simpan Tindak Lanjut
        </Button>
      </div>
    </form>
  );
}

export function ReturnBody({ data, compact = false }: { data: ReturnShow; compact?: boolean }) {
  const doc = data.return;
  const items = doc.items ?? [];
  const foreign = doc.foreign_items ?? [];
  const damaged = Number(doc.damaged_quantity ?? 0);
  const missing = Number(doc.missing_quantity ?? 0);

  return (
    <div className="space-y-5">
      {data.neverShipped ? (
        <div className="flex items-start gap-2.5 rounded-lg bg-amber-100 px-4 py-3 text-sm text-amber-900" role="alert">
          <Icons.warning className="mt-0.5 size-4 shrink-0 text-amber-700" aria-hidden="true" />
          <span>{data.neverShipped}</span>
        </div>
      ) : null}

      <div className={cn("grid grid-cols-1 gap-5", !compact && "lg:grid-cols-3")}>
        <div className={cn("min-w-0 space-y-5", !compact && "lg:col-span-2")}>
          {doc.requires_resi_scan ? (
            <div className={cn("rounded-2xl border p-4 sm:p-5", doc.is_resi_verified ? "border-emerald-200 bg-emerald-50" : "border-line bg-white")}>
              <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="flex items-start gap-3">
                  <span className={cn("inline-flex size-11 shrink-0 items-center justify-center rounded-xl", doc.is_resi_verified ? "bg-emerald-100 text-emerald-700" : "bg-stone-100 text-stone-700")}>
                    {doc.is_resi_verified ? <Icons.circleCheck className="size-5" aria-hidden="true" /> : <Icons.key className="size-5" aria-hidden="true" />}
                  </span>
                  <div className="min-w-0">
                    <p className={cn("text-sm font-semibold", doc.is_resi_verified ? "text-emerald-800" : "text-ink")}>{doc.is_resi_verified ? "Resi retur terverifikasi" : "Resi retur belum discan"}</p>
                    <p className={cn("mt-0.5 break-all text-xs", doc.is_resi_verified ? "text-emerald-700/80" : "text-stone-500")}>
                      Resi <span className="font-mono">{doc.tracking_number}</span>
                      {doc.is_resi_verified && doc.resi_verified_at ? ` · ${formatDateTime(doc.resi_verified_at)}` : ""}
                    </p>
                  </div>
                </div>
                {doc.is_editable ? (
                  <Can ability="returns.scan">
                    <Button asChild variant="secondary" size="sm">
                      <Link href={`/returns/detail/scan?id=${doc.id}`}>
                        <Icons.search /> Buka Panel Scan
                      </Link>
                    </Button>
                  </Can>
                ) : null}
              </div>
            </div>
          ) : null}

          <Card className="overflow-hidden">
            <CardHeader
              title="Barang Retur"
              description={`${items.length} baris · ${formatNumber(doc.good_quantity)} layak jual · ${formatNumber(damaged)} rusak · ${formatNumber(missing)} hilang`}
            />
            <ul className="divide-y divide-stone-100">
              {items.map((item) => (
                <li key={item.id} className="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-5">
                  <div className="min-w-0 flex-1">
                    {item.product ? (
                      <Link href={`/products/detail?id=${item.product.id}`} className="text-sm font-medium text-ink underline-offset-4 hover:underline">
                        {item.product.name}
                      </Link>
                    ) : (
                      <span className="text-sm text-stone-400">Barang dihapus</span>
                    )}
                    {item.product ? (
                      <div className="mt-1">
                        <Sku value={item.product.sku} />
                      </div>
                    ) : null}
                    {item.note ? <p className="mt-0.5 text-[11px] text-stone-500">{item.note}</p> : null}
                  </div>
                  <div className="flex flex-wrap gap-1.5" aria-label="Kondisi">
                    {item.good_quantity > 0 ? (
                      <Badge tone="success">
                        <Icons.circleCheck className="size-3" aria-hidden="true" /> {formatNumber(item.good_quantity)} layak jual
                      </Badge>
                    ) : null}
                    {item.damaged_quantity > 0 ? (
                      <Badge tone="danger">
                        <Icons.warning className="size-3" aria-hidden="true" /> {formatNumber(item.damaged_quantity)} rusak
                      </Badge>
                    ) : null}
                    {item.missing_quantity > 0 ? (
                      <Badge tone="warning">
                        <Icons.circleX className="size-3" aria-hidden="true" /> {formatNumber(item.missing_quantity)} hilang
                      </Badge>
                    ) : null}
                    {!item.is_checked ? <Badge tone="neutral">Belum diperiksa</Badge> : null}
                  </div>
                  <p className="shrink-0 text-sm sm:w-24 sm:text-right">
                    <span className="font-semibold text-ink tabular">{formatNumber(item.quantity)}</span> <span className="text-xs text-stone-400">{item.product?.unit}</span>
                  </p>
                </li>
              ))}
            </ul>
            {damaged > 0 || missing > 0 ? (
              <div className="flex items-start gap-2.5 border-t border-amber-100 bg-amber-50 px-4 py-3 text-xs text-amber-800 sm:px-5">
                <Icons.warning className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>
                  {damaged > 0 ? `${formatNumber(damaged)} unit rusak tidak ditambahkan ke stok siap jual, tetapi tetap tercatat. ` : ""}
                  {missing > 0 ? `${formatNumber(missing)} unit tercatat pada resi namun tidak ditemukan di dalam paket.` : ""}
                </span>
              </div>
            ) : null}
          </Card>

          {foreign.length > 0 ? (
            <Card className="overflow-hidden">
              <CardHeader
                title="Barang Bukan Milik Kita"
                description={`${foreign.length} baris · ${formatNumber(doc.foreign_quantity)} unit · tidak masuk stok`}
                action={doc.foreign_status_label ? <Badge tone={toneFromVariant(doc.foreign_status_variant)}>{doc.foreign_status_label}</Badge> : null}
              />
              <ul className="divide-y divide-stone-100">
                {foreign.map((f) => (
                  <li key={f.id} className="flex items-center gap-3 px-4 py-3 sm:px-5">
                    {f.photo_url ? (
                      <a href={f.photo_url} target="_blank" rel="noopener" className="shrink-0">
                        <img src={f.photo_url} alt={`Foto ${f.description}`} className="size-14 rounded-lg object-cover ring-1 ring-stone-100" />
                      </a>
                    ) : (
                      <span className="inline-flex size-14 shrink-0 items-center justify-center rounded-lg bg-stone-100 text-center text-[11px] text-stone-400">Tanpa foto</span>
                    )}
                    <div className="min-w-0 flex-1">
                      <p className="text-sm font-medium text-ink">{f.description}</p>
                      <p className="text-xs text-stone-500">Dicatat {formatDateTime(f.created_at)}</p>
                    </div>
                    <span className="shrink-0 text-sm font-semibold text-ink tabular">
                      {formatNumber(f.quantity)} <span className="text-xs font-normal text-stone-400">unit</span>
                    </span>
                  </li>
                ))}
              </ul>
              <div className="border-t border-line px-4 py-4 sm:px-5">
                <Can ability="returns.post" fallback={<p className="text-sm text-stone-600">{doc.foreign_note || "Belum ada catatan tindak lanjut."}</p>}>
                  <ForeignFollowup key={`${doc.foreign_status}-${doc.foreign_updated_at}`} doc={doc} />
                </Can>
              </div>
            </Card>
          ) : null}

          {doc.note ? (
            <Card>
              <CardHeader title="Catatan" />
              <CardBody>
                <p className="whitespace-pre-line text-sm text-stone-600">{doc.note}</p>
              </CardBody>
            </Card>
          ) : null}
        </div>

        <Card className="h-fit">
          <CardHeader title="Status Dokumen" />
          <CardBody className="space-y-5">
            <ApprovalStatus doc={doc} />
            {doc.is_editable ? <Blockers items={doc.posting_blockers} /> : null}
            <dl className="space-y-3 border-t border-line pt-4">
              <InfoRow label="Asal">{doc.is_marketplace ? doc.marketplace : "Non-marketplace"}</InfoRow>
              <InfoRow label="Alasan">{doc.reason || "-"}</InfoRow>
              <InfoRow label="Resi retur">
                <span className="break-all font-mono text-xs">{doc.tracking_number || "Tanpa resi"}</span>
              </InfoRow>
              <InfoRow label="Nomor pesanan">
                <span className="break-all font-mono text-xs">{doc.reference || "-"}</span>
              </InfoRow>
              {doc.warehouse ? <InfoRow label="Gudang">{doc.warehouse.name}</InfoRow> : null}
              <InfoRow label="Dibuat oleh">{doc.user?.name ?? "-"}</InfoRow>
            </dl>
          </CardBody>
        </Card>
      </div>
    </div>
  );
}

export function ReturnSheetBody({ id }: { id: string }) {
  const { data, error, refetch, isLoading } = useReturn(id);
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-2">
        <ReturnActions doc={data.return} />
      </div>
      <ReturnBody data={data} compact />
    </div>
  );
}
