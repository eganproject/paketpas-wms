"use client";

/** Detail penyesuaian stok (admin/adjustments/show), dipakai di panel kanan dan halaman penuh. */

import Link from "next/link";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import { ApprovalActions, ApprovalStatus, Blockers, InfoRow, differenceClass, signed, type ApprovalDoc, type PersonRef } from "./shared";

export interface AdjustmentItem {
  id: number;
  product_id: number;
  system_quantity: number;
  actual_quantity: number;
  applied_difference: number | null;
  note: string | null;
  difference: number;
  applied_differently: boolean;
  product?: { id: number; sku: string; name: string; unit: string } | null;
}

export interface Adjustment extends ApprovalDoc {
  date: string;
  reason: string;
  note: string | null;
  bucket: string;
  bucket_label: string;
  is_for_damaged: boolean;
  items_count?: number;
  increase_quantity: number | null;
  decrease_quantity: number | null;
  changed_count: number | null;
  posting_blockers: string[] | null;
  created_at: string;
  user?: PersonRef | null;
  items?: AdjustmentItem[];
}

export function useAdjustment(id: string | null) {
  return useAdminPage<{ adjustment: Adjustment }>(id ? `/admin/adjustments/${id}` : null);
}

export function adjustmentSubtitle(a: Adjustment) {
  return `${formatDate(a.date)} · ${a.bucket_label} · ${a.reason}`;
}

/** Tombol di kepala halaman: Ubah, Setujui/Ajukan, Hapus, atau Setujui/Tarik Kembali. */
export function AdjustmentActions({ adjustment }: { adjustment: Adjustment }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const submit = useAdminAction({ followRedirect: false });
  const remove = useAdminAction();

  if (!adjustment.is_editable) return <ApprovalActions doc={adjustment} prefix="adjustments" />;

  const approver = can("adjustments.approve");

  const onSubmit = async () => {
    if (approver) {
      const ok = await confirm({ title: "Terapkan penyesuaian stok ini?", description: "Saldo stok langsung diubah sesuai dokumen dan tidak bisa dibatalkan.", confirmLabel: "Ya, terapkan" });
      if (!ok) return;
    }
    submit.mutate({ method: "POST", path: `/admin/adjustments/${adjustment.id}/submit` });
  };

  const onDelete = async () => {
    const ok = await confirm({ title: "Hapus dokumen ini?", description: `Draft ${adjustment.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/adjustments/${adjustment.id}` });
  };

  return (
    <>
      <Can ability="adjustments.update">
        <Button asChild variant="secondary">
          <Link href={`/adjustments/detail/edit?id=${adjustment.id}`}>
            <Icons.pencil /> Ubah
          </Link>
        </Button>
      </Can>
      <Can ability="adjustments.post">
        <Button onClick={onSubmit} loading={submit.isPending}>
          {approver ? <Icons.check /> : <Icons.clock />}
          {approver ? "Setujui & Ubah Stok" : "Ajukan Persetujuan"}
        </Button>
      </Can>
      <Can ability="adjustments.delete">
        <Button variant="danger-outline" onClick={onDelete} loading={remove.isPending}>
          <Icons.trash /> Hapus
        </Button>
      </Can>
    </>
  );
}

export function AdjustmentBody({ adjustment, compact = false }: { adjustment: Adjustment; compact?: boolean }) {
  const items = adjustment.items ?? [];
  const appliedDifferently = adjustment.is_posted && items.some((i) => i.applied_differently);

  return (
    <div className={cn("grid grid-cols-1 gap-5", !compact && "lg:grid-cols-3")}>
      <div className={cn("space-y-5", !compact && "lg:col-span-2")}>
        <div className="grid grid-cols-3 gap-2 sm:gap-4">
          <div className="rounded-2xl border border-line bg-white p-3 sm:p-5">
            <p className="text-xs text-stone-500">Baris Berselisih</p>
            <p className="mt-1 text-xl font-semibold text-ink tabular sm:text-2xl">{formatNumber(adjustment.changed_count)}</p>
            <p className="text-[11px] text-stone-400">dari {formatNumber(items.length)} baris</p>
          </div>
          <div className="rounded-2xl border border-emerald-200 bg-emerald-50 p-3 sm:p-5">
            <p className="text-xs text-emerald-700/70">Stok Bertambah</p>
            <p className="mt-1 text-xl font-semibold text-emerald-700 tabular sm:text-2xl">+{formatNumber(adjustment.increase_quantity)}</p>
            <p className="text-[11px] text-emerald-700/70">unit</p>
          </div>
          <div className="rounded-2xl border border-red-200 bg-red-50 p-3 sm:p-5">
            <p className="text-xs text-red-700/70">Stok Berkurang</p>
            <p className="mt-1 text-xl font-semibold text-red-700 tabular sm:text-2xl">-{formatNumber(adjustment.decrease_quantity)}</p>
            <p className="text-[11px] text-red-700/70">unit</p>
          </div>
        </div>

        <Card className="overflow-hidden">
          <CardHeader title="Hasil Hitung" description={`${formatNumber(items.length)} baris diperiksa`} />
          <ul className="divide-y divide-stone-100 md:hidden">
            {items.map((item) => (
              <li key={item.id} className={cn("px-4 py-3", item.difference !== 0 && "bg-stone-50/60")}>
                <ItemName item={item} />
                <dl className="mt-2 grid grid-cols-3 gap-2 text-xs">
                  <div>
                    <dt className="text-stone-400">Tercatat</dt>
                    <dd className="font-medium text-stone-600 tabular">{formatNumber(item.system_quantity)}</dd>
                  </div>
                  <div>
                    <dt className="text-stone-400">Hitung Fisik</dt>
                    <dd className="font-semibold text-ink tabular">{formatNumber(item.actual_quantity)}</dd>
                  </div>
                  <div>
                    <dt className="text-stone-400">Selisih</dt>
                    <dd className={cn("font-semibold tabular", differenceClass(item.difference))}>{signed(item.difference)}</dd>
                    <Applied item={item} />
                  </div>
                </dl>
              </li>
            ))}
          </ul>
          <div className="hidden overflow-x-auto md:block">
            <table className="w-full text-sm">
              <caption className="sr-only">Hasil hitung per barang</caption>
              <thead className="bg-stone-50 text-xs text-stone-500">
                <tr>
                  <th scope="col" className="px-5 py-2.5 text-left font-medium">Barang</th>
                  <th scope="col" className="px-3 py-2.5 text-right font-medium" title="Saldo yang dikoreksi menurut sistem saat dokumen dibuat.">Tercatat</th>
                  <th scope="col" className="px-3 py-2.5 text-right font-medium" title="Jumlah sebenarnya di rak.">Hitung Fisik</th>
                  <th scope="col" className="px-5 py-2.5 text-right font-medium" title="Hitung fisik dikurangi tercatat. Selisih ini yang diterapkan ke stok saat disetujui.">Selisih</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-stone-100">
                {items.map((item) => (
                  <tr key={item.id} className={cn(item.difference !== 0 && "bg-stone-50/50")}>
                    <td className="px-5 py-3">
                      <ItemName item={item} />
                    </td>
                    <td className="px-3 py-3 text-right text-stone-500 tabular">
                      {formatNumber(item.system_quantity)} <span className="text-xs text-stone-400">{item.product?.unit}</span>
                    </td>
                    <td className="px-3 py-3 text-right font-semibold text-ink tabular">
                      {formatNumber(item.actual_quantity)} <span className="text-xs font-normal text-stone-400">{item.product?.unit}</span>
                    </td>
                    <td className="px-5 py-3 text-right">
                      <span className={cn("font-semibold tabular", item.difference === 0 ? "text-stone-300" : differenceClass(item.difference))}>{signed(item.difference)}</span>
                      <Applied item={item} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {appliedDifferently ? (
            <div className="flex items-start gap-2.5 border-t border-amber-100 bg-amber-50 px-4 py-3 text-xs text-amber-800 sm:px-5">
              <Icons.warning className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
              <span>Saldo tercatat sempat berubah antara dokumen disusun dan disetujui, sehingga selisih yang dibukukan berbeda. Stok akhirnya tetap sama dengan hasil hitung fisik.</span>
            </div>
          ) : null}
        </Card>

        {adjustment.note ? (
          <Card>
            <CardHeader title="Catatan" />
            <CardBody>
              <p className="whitespace-pre-line text-sm text-stone-600">{adjustment.note}</p>
            </CardBody>
          </Card>
        ) : null}
      </div>

      <Card className="h-fit">
        <CardHeader title="Status Dokumen" />
        <CardBody className="space-y-5">
          <ApprovalStatus doc={adjustment} />
          {adjustment.is_editable ? <Blockers items={adjustment.posting_blockers} /> : null}
          <dl className="space-y-3 border-t border-line pt-4">
            <InfoRow label="Saldo dikoreksi">
              <Badge tone={adjustment.is_for_damaged ? "danger" : "neutral"}>{adjustment.bucket_label}</Badge>
            </InfoRow>
            <InfoRow label="Alasan">{adjustment.reason}</InfoRow>
            <InfoRow label="Tanggal hitung">{formatDate(adjustment.date)}</InfoRow>
            {adjustment.warehouse ? <InfoRow label="Gudang">{adjustment.warehouse.name}</InfoRow> : null}
            <InfoRow label="Dibuat oleh">{adjustment.user?.name ?? "-"}</InfoRow>
            <InfoRow label="Dibuat pada">{formatDateTime(adjustment.created_at)}</InfoRow>
          </dl>
        </CardBody>
      </Card>
    </div>
  );
}

function ItemName({ item }: { item: AdjustmentItem }) {
  return (
    <div className="min-w-0">
      {item.product ? (
        <Link href={`/products/detail?id=${item.product.id}`} className="font-medium text-ink underline-offset-4 hover:underline">
          {item.product.name}
        </Link>
      ) : (
        <span className="text-stone-400">Barang dihapus</span>
      )}
      {item.product ? (
        <div className="mt-1">
          <Sku value={item.product.sku} />
        </div>
      ) : null}
      {item.note ? <p className="mt-0.5 text-[11px] text-stone-500">{item.note}</p> : null}
    </div>
  );
}

function Applied({ item }: { item: AdjustmentItem }) {
  if (!item.applied_differently) return null;
  return <p className="text-[11px] text-amber-600">dibukukan {signed(item.applied_difference)}</p>;
}

/** Isi panel kanan di daftar penyesuaian. */
export function AdjustmentSheetBody({ id }: { id: string }) {
  const { data, error, refetch, isLoading } = useAdjustment(id);
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;
  const adjustment = data.adjustment;
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-2">
        <AdjustmentActions adjustment={adjustment} />
      </div>
      <AdjustmentBody adjustment={adjustment} compact />
    </div>
  );
}
