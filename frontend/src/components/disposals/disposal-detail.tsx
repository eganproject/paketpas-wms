"use client";

/** Detail penanganan barang rusak (admin/disposals/show + partials/supplier-return). */

import Link from "next/link";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { LotBadge } from "@/components/lots/lot-badge";
import { Sku } from "@/components/domain/product";
import { ApprovalActions, ApprovalStatus, Blockers, InfoRow, isoDate, toneFromVariant } from "@/components/adjustments/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Textarea, DateInput } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatDate, formatNumber, todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { Disposal } from "./types";

export interface DisposalShow {
  disposal: Disposal;
  returnOverdue?: boolean;
}

export function useDisposal(id: string | null) {
  return useAdminPage<DisposalShow>(id ? `/admin/disposals/${id}` : null);
}

export function disposalSubtitle(d: Disposal) {
  return `${d.action_label} · ${formatDate(d.date)}`;
}

export function DisposalActions({ doc }: { doc: Disposal }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const submit = useAdminAction({ followRedirect: false });
  const remove = useAdminAction();

  if (!doc.is_editable) return <ApprovalActions doc={doc} prefix="disposals" />;

  const approver = can("disposals.approve");
  const onSubmit = async () => {
    if (approver) {
      const ok = await confirm({
        title: doc.is_rework ? "Proses rakit ulang ini?" : "Proses dokumen ini?",
        description: doc.is_rework ? "Bahan keluar dari stok karantina dan hasilnya masuk stok layak jual sekarang. Dokumen tidak bisa dibatalkan." : "Stok bergerak sekarang dan dokumen tidak bisa dibatalkan.",
        confirmLabel: "Ya, proses",
      });
      if (!ok) return;
    }
    submit.mutate({ method: "POST", path: `/admin/disposals/${doc.id}/submit` });
  };
  const onDelete = async () => {
    const ok = await confirm({ title: "Hapus dokumen ini?", description: `Draft ${doc.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/disposals/${doc.id}` });
  };

  return (
    <>
      <Can ability="disposals.post">
        <Button onClick={onSubmit} loading={submit.isPending}>
          {approver ? <Icons.check /> : <Icons.clock />}
          {approver ? "Setujui & Kurangi Stok" : "Ajukan Persetujuan"}
        </Button>
      </Can>
      <Can ability="disposals.delete">
        <Button variant="danger-outline" onClick={onDelete} loading={remove.isPending}>
          <Icons.trash /> Hapus
        </Button>
      </Can>
    </>
  );
}

const bucketName = (d: Disposal) => (d.is_from_damaged ? "stok karantina" : "stok layak jual");

type Panel = "ship" | "cancel" | "replace" | "reject" | null;

function SupplierReturn({ doc, overdue }: { doc: Disposal; overdue: boolean }) {
  const { can } = useSession();
  const canAct = can("disposals.post") && !doc.is_return_closed;
  const [panel, setPanel] = useState<Panel>(null);
  const toggle = (value: Panel) => setPanel((current) => (current === value ? null : value));

  const ship = useForm({ shipped_at: doc.shipped_at ? isoDate(doc.shipped_at) : todayIso(), courier: doc.courier ?? "", tracking_number: doc.tracking_number ?? "" });
  const cancel = useForm({ cancel_note: "" });
  const reject = useForm({ close_note: "", back_to_warehouse: false });
  const replace = useForm({ date: todayIso(), note: "" });
  const [replacements, setReplacements] = useState<Record<number, string>>({});

  // Kegagalan layanan stok kembali sebagai flash error lewat back(): panelnya tetap terbuka.
  const done = (result: { flash?: unknown }) => {
    const flash = result.flash as Record<string, unknown> | undefined;
    if (!flash || !("error" in flash)) setPanel(null);
  };
  const shipAction = useAdminAction({ followRedirect: false, onSuccess: done, onError: (e) => ship.setErrors(e.errors ?? {}) });
  const cancelAction = useAdminAction({ followRedirect: false, onSuccess: done, onError: (e) => cancel.setErrors(e.errors ?? {}) });
  const rejectAction = useAdminAction({ followRedirect: false, onSuccess: done, onError: (e) => reject.setErrors(e.errors ?? {}) });
  const replaceAction = useAdminAction({
    followRedirect: false,
    onSuccess: (result) => {
      done(result);
      const flash = result.flash as Record<string, unknown> | undefined;
      if (!flash || !("error" in flash)) setReplacements({});
    },
    onError: (e) => replace.setErrors(e.errors ?? {}),
  });

  const items = doc.items ?? [];
  const replacing = canAct && doc.is_return_sent && panel === "replace";
  const days = doc.days_with_supplier;

  return (
    <Card className="overflow-hidden">
      <CardHeader
        title="Retur ke Pemasok"
        description={`${doc.supplier?.name ?? "Pemasok belum dipilih"}${days !== null && days !== undefined ? ` · ${days} hari di pemasok` : ""}`}
        action={
          <div className="flex flex-wrap items-center justify-end gap-2">
            {doc.return_status_label ? <Badge tone={toneFromVariant(doc.return_status_variant)}>{doc.return_status_label}</Badge> : null}
            {overdue ? <Badge tone="danger">Terlambat</Badge> : null}
          </div>
        }
      />
      <div className="flex flex-wrap gap-2 border-b border-line px-4 pb-3 sm:px-5">
        {!doc.is_return_cancelled ? (
          <Button asChild variant="secondary" size="sm">
            <a href={`/admin/disposals/${doc.id}/surat-jalan`} download>
              <Icons.download /> Surat Jalan
            </a>
          </Button>
        ) : null}
        {canAct ? (
          <>
            <Button variant="secondary" size="sm" onClick={() => toggle("ship")} aria-expanded={panel === "ship"}>
              <Icons.truck /> {doc.is_return_unsent ? "Tandai Dikirim" : "Ubah Pengiriman"}
            </Button>
            {doc.is_return_unsent ? (
              <Button variant="danger-outline" size="sm" onClick={() => toggle("cancel")} aria-expanded={panel === "cancel"}>
                <Icons.circleX /> Batal Kirim
              </Button>
            ) : null}
            {doc.is_return_sent ? (
              <>
                <Button size="sm" onClick={() => toggle("replace")} aria-expanded={panel === "replace"}>
                  <Icons.packageCheck /> Terima Pengganti
                </Button>
                <Button variant="danger-outline" size="sm" onClick={() => toggle("reject")} aria-expanded={panel === "reject"}>
                  <Icons.circleX /> Ditolak Pemasok
                </Button>
              </>
            ) : null}
          </>
        ) : null}
      </div>

      <dl className="grid grid-cols-2 gap-4 border-b border-line px-4 py-3 text-sm sm:grid-cols-4 sm:px-5">
        <div>
          <dt className="text-xs text-stone-500">Tanggal kirim</dt>
          <dd className="font-medium text-ink">{doc.shipped_at ? formatDate(doc.shipped_at) : "-"}</dd>
        </div>
        <div>
          <dt className="text-xs text-stone-500">Ekspedisi</dt>
          <dd className="font-medium text-ink">{doc.courier || "-"}</dd>
        </div>
        <div>
          <dt className="text-xs text-stone-500">No. resi</dt>
          <dd className="break-all font-mono font-medium text-ink">{doc.tracking_number || "-"}</dd>
        </div>
        <div>
          <dt className="text-xs text-stone-500">Selesai</dt>
          <dd className="font-medium text-ink">
            {doc.closed_at ? formatDate(doc.closed_at) : "-"}
            {doc.closer ? <span className="text-xs font-normal text-stone-400"> oleh {doc.closer.name}</span> : null}
          </dd>
        </div>
      </dl>

      {canAct && panel === "ship" ? (
        <form
          className="grid grid-cols-1 gap-3 border-b border-line bg-stone-50/60 px-4 py-4 sm:grid-cols-4 sm:items-end sm:px-5"
          onSubmit={(e) => {
            e.preventDefault();
            ship.setErrors({});
            shipAction.mutate({ method: "POST", path: `/admin/disposals/${doc.id}/ship`, body: { ...ship.values, courier: ship.values.courier || null, tracking_number: ship.values.tracking_number || null } });
          }}
        >
          <Field label="Tanggal kirim" error={ship.error("shipped_at")} required>
            <DateInput value={ship.values.shipped_at} onChange={(e) => ship.set("shipped_at", e.target.value)} />
          </Field>
          <Field label="Ekspedisi (opsional)" error={ship.error("courier")}>
            <Input value={ship.values.courier} placeholder="Misal: JNE, kurir sendiri" onChange={(e) => ship.set("courier", e.target.value)} />
          </Field>
          <Field label="No. resi (opsional)" error={ship.error("tracking_number")}>
            <Input value={ship.values.tracking_number} onChange={(e) => ship.set("tracking_number", e.target.value)} />
          </Field>
          <Button type="submit" loading={shipAction.isPending}>
            <Icons.check /> Simpan Pengiriman
          </Button>
        </form>
      ) : null}

      {canAct && doc.is_return_unsent && panel === "cancel" ? (
        <form
          className="space-y-3 border-b border-line bg-red-50/40 px-4 py-4 sm:px-5"
          onSubmit={(e) => {
            e.preventDefault();
            cancel.setErrors({});
            cancelAction.mutate({ method: "POST", path: `/admin/disposals/${doc.id}/cancel-return`, body: { cancel_note: cancel.values.cancel_note || null } });
          }}
        >
          <p className="text-sm text-stone-700">
            Barangnya tidak jadi dikirim ke pemasok. <span className="font-semibold">{formatNumber(doc.outstanding_quantity)} unit</span> kembali ke {bucketName(doc)}, dan retur ini ditutup.
          </p>
          <Field label="Alasan (opsional)" error={cancel.error("cancel_note")}>
            <Input value={cancel.values.cancel_note} placeholder="Misal: pemasok minta barang dimusnahkan saja." onChange={(e) => cancel.set("cancel_note", e.target.value)} />
          </Field>
          <Button type="submit" variant="danger" loading={cancelAction.isPending}>
            <Icons.circleX /> Batalkan Retur
          </Button>
        </form>
      ) : null}

      {canAct && doc.is_return_sent && panel === "reject" ? (
        <form
          className="space-y-3 border-b border-line bg-red-50/40 px-4 py-4 sm:px-5"
          onSubmit={(e) => {
            e.preventDefault();
            reject.setErrors({});
            rejectAction.mutate({ method: "POST", path: `/admin/disposals/${doc.id}/reject-return`, body: { close_note: reject.values.close_note, back_to_warehouse: reject.values.back_to_warehouse ? 1 : 0 } });
          }}
        >
          <p className="text-sm text-stone-700">
            Sisa <span className="font-semibold">{formatNumber(doc.outstanding_quantity)} unit</span> yang belum diganti akan ditutup sebagai ditolak pemasok, dan retur ini selesai.
          </p>
          <Field label="Alasan ditolak" error={reject.error("close_note")} required>
            <Textarea rows={2} value={reject.values.close_note} placeholder="Misal: kerusakan karena penyimpanan, bukan cacat produksi." onChange={(e) => reject.set("close_note", e.target.value)} />
          </Field>
          <Checkbox
            checked={reject.values.back_to_warehouse}
            onChange={(e) => reject.set("back_to_warehouse", e.target.checked)}
            label={`Barangnya dikirim balik oleh pemasok, masukkan lagi ke ${bucketName(doc)}.`}
          />
          <Button type="submit" variant="danger" loading={rejectAction.isPending}>
            <Icons.circleX /> Tutup sebagai Ditolak
          </Button>
        </form>
      ) : null}

      <form
        onSubmit={(e) => {
          e.preventDefault();
          replace.setErrors({});
          replaceAction.mutate({
            method: "POST",
            path: `/admin/disposals/${doc.id}/replace`,
            body: { date: replace.values.date, note: replace.values.note || null, replacements: Object.fromEntries(Object.entries(replacements).filter(([, v]) => v !== "")) },
          });
        }}
      >
        <ul className="divide-y divide-stone-100 md:hidden">
          {items.map((item) => (
            <li key={item.id} className="px-4 py-3">
              <p className="text-sm font-medium text-ink">{item.product?.name ?? "Barang dihapus"}</p>
              {item.product ? (
                <div className="mt-1">
                  <Sku value={item.product.sku} />
                  {item.lot ? <LotBadge code={item.lot.lot_code} expiry={item.lot.expiry_date} className="ml-1.5" /> : null}
                </div>
              ) : null}
              <dl className="mt-2 grid grid-cols-4 gap-2 text-center text-xs">
                <div>
                  <dt className="text-stone-500">Dikirim</dt>
                  <dd className="font-semibold tabular">{formatNumber(item.quantity)}</dd>
                </div>
                <div>
                  <dt className="text-stone-500">Diganti</dt>
                  <dd className="font-semibold text-emerald-700 tabular">{formatNumber(item.replaced_quantity)}</dd>
                </div>
                <div>
                  <dt className="text-stone-500">Ditolak</dt>
                  <dd className="font-semibold text-red-600 tabular">{formatNumber(item.rejected_quantity)}</dd>
                </div>
                <div>
                  <dt className="text-stone-500">Sisa</dt>
                  <dd className="font-semibold text-ink tabular">{formatNumber(item.outstanding_quantity)}</dd>
                </div>
              </dl>
              {replacing ? <ReplacementInput item={item} value={replacements[item.id] ?? ""} onChange={(v) => setReplacements((r) => ({ ...r, [item.id]: v }))} className="mt-2" /> : null}
            </li>
          ))}
        </ul>
        <div className="hidden overflow-x-auto md:block">
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b border-line text-left text-xs text-stone-500">
                <th className="px-5 py-2.5 font-medium">Barang</th>
                <th className="px-3 py-2.5 text-right font-medium">Dikirim</th>
                <th className="px-3 py-2.5 text-right font-medium">Diganti</th>
                <th className="px-3 py-2.5 text-right font-medium">Ditolak</th>
                <th className="px-3 py-2.5 text-right font-medium">Sisa Ditunggu</th>
                {replacing ? <th className="px-5 py-2.5 text-right font-medium">Terima Sekarang</th> : null}
              </tr>
            </thead>
            <tbody className="divide-y divide-stone-100">
              {items.map((item) => (
                <tr key={item.id}>
                  <td className="px-5 py-3">
                    <p className="font-medium text-ink">{item.product?.name ?? "Barang dihapus"}</p>
                    {item.product ? (
                      <div className="mt-1">
                        <Sku value={item.product.sku} />
                        {item.lot ? <LotBadge code={item.lot.lot_code} expiry={item.lot.expiry_date} className="ml-1.5" /> : null}
                      </div>
                    ) : null}
                  </td>
                  <td className="px-3 py-3 text-right tabular">{formatNumber(item.quantity)}</td>
                  <td className="px-3 py-3 text-right text-emerald-700 tabular">{formatNumber(item.replaced_quantity)}</td>
                  <td className="px-3 py-3 text-right text-red-600 tabular">{formatNumber(item.rejected_quantity)}</td>
                  <td className="px-3 py-3 text-right font-semibold text-ink tabular">{formatNumber(item.outstanding_quantity)}</td>
                  {replacing ? (
                    <td className="px-5 py-3 text-right">
                      <ReplacementInput item={item} value={replacements[item.id] ?? ""} onChange={(v) => setReplacements((r) => ({ ...r, [item.id]: v }))} className="ml-auto" />
                    </td>
                  ) : null}
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        {replacing ? (
          <div className="border-t border-line bg-emerald-50/40 px-4 py-4 sm:px-5">
            {replace.error("replacements") ? <p className="mb-2 text-xs font-medium text-red-600">{replace.error("replacements")}</p> : null}
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-4 sm:items-end">
              <Field label="Tanggal diterima" error={replace.error("date")} required>
                <DateInput value={replace.values.date} onChange={(e) => replace.set("date", e.target.value)} />
              </Field>
              <Field label="Catatan (opsional)" error={replace.error("note")} className="sm:col-span-2">
                <Input value={replace.values.note} placeholder="Misal: nomor surat jalan pemasok" onChange={(e) => replace.set("note", e.target.value)} />
              </Field>
              <Button type="submit" loading={replaceAction.isPending}>
                <Icons.check /> Terima ke Stok Layak Jual
              </Button>
            </div>
          </div>
        ) : null}
      </form>

      {(doc.replacements?.length ?? 0) > 0 || doc.close_note || doc.is_return_cancelled ? (
        <div className="space-y-2 border-t border-line px-4 py-3 text-sm sm:px-5">
          <p className="text-xs font-medium uppercase tracking-wide text-stone-400">Riwayat tindak lanjut</p>
          {[...(doc.replacements ?? [])]
            .sort((a, b) => a.date.localeCompare(b.date))
            .map((r) => (
              <p key={r.id} className="text-stone-700">
                <span className="font-medium">{formatDate(r.date)}</span> · pengganti diterima {(r.items ?? []).map((line) => `${line.product?.name ?? "Barang"} ${line.quantity}`).join(", ")}
                {r.user ? <span className="text-stone-400"> oleh {r.user.name}</span> : null}
                {r.note ? <span className="text-stone-500">, {r.note}</span> : null}
              </p>
            ))}
          {doc.is_return_cancelled ? (
            <p className="text-stone-700">
              <span className="font-medium text-ink">Batal dikirim:</span> unitnya kembali ke {bucketName(doc)}.{doc.close_note ? ` ${doc.close_note}` : ""}
            </p>
          ) : doc.close_note ? (
            <p className="text-stone-700">
              <span className="font-medium text-red-600">Ditolak pemasok:</span> {doc.close_note}
            </p>
          ) : null}
        </div>
      ) : null}
    </Card>
  );
}

function ReplacementInput({ item, value, onChange, className }: { item: { id: number; outstanding_quantity: number; product?: { name: string } | null }; value: string; onChange: (value: string) => void; className?: string }) {
  if (item.outstanding_quantity <= 0) return <span className={cn("block text-xs text-stone-400", className)}>lengkap</span>;
  return (
    <Input
      type="number"
      min={0}
      max={item.outstanding_quantity}
      inputMode="numeric"
      value={value}
      aria-label={`Terima sekarang ${item.product?.name ?? ""}`}
      onChange={(e) => onChange(e.target.value)}
      className={cn("w-24 text-right tabular", className)}
    />
  );
}

export function DisposalBody({ data, compact = false }: { data: DisposalShow; compact?: boolean }) {
  const doc = data.disposal;
  const items = doc.items ?? [];
  const outputs = doc.outputs ?? [];

  return (
    <div className="space-y-5">
      <div className={cn("grid grid-cols-1 gap-5", !compact && "lg:grid-cols-3")}>
        <Card className={cn("overflow-hidden", !compact && "lg:col-span-2")}>
          <CardHeader title={doc.is_rework ? "Bahan dari Karantina" : "Barang yang Ditangani"} description={`${items.length} baris · total ${formatNumber(doc.total_quantity)} unit`} />
          <ul className="divide-y divide-stone-100">
            <li className="hidden items-center gap-4 px-5 py-2 text-xs font-medium text-stone-500 sm:flex">
              <span className="flex-1">Barang</span>
              <span className="w-32 text-right" title="Saldo asal barang ini di gudang saat ini.">
                {doc.is_from_damaged ? "Stok Karantina" : "Stok Layak Jual"}
              </span>
              <span className="w-28 text-right" title="Unit yang ditangani lewat dokumen ini (dimusnahkan, dikembalikan, dll).">
                Ditangani
              </span>
            </li>
            {items.map((item) => (
              <li key={item.id} className="flex flex-col gap-1.5 px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-5">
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
                      {item.lot ? <LotBadge code={item.lot.lot_code} expiry={item.lot.expiry_date} className="ml-1.5" /> : null}
                    </div>
                  ) : null}
                </div>
                <p className="text-sm text-stone-500 tabular sm:w-32 sm:text-right">
                  <span className="sm:hidden">{doc.is_from_damaged ? "Stok karantina " : "Stok layak jual "}</span>
                  {formatNumber(doc.is_from_damaged ? item.product?.damaged_stock : item.product?.stock)} {item.product?.unit}
                </p>
                <p className="text-sm sm:w-28 sm:text-right">
                  <span className="text-xs text-stone-500 sm:hidden">Ditangani </span>
                  <span className="font-semibold text-ink tabular">{formatNumber(item.quantity)}</span> <span className="text-xs text-stone-400">{item.product?.unit}</span>
                </p>
              </li>
            ))}
          </ul>
          {doc.is_rework ? (
            <div className="border-t border-line">
              <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 pb-1 pt-4 sm:px-5">
                <h3 className="text-sm font-semibold text-ink">Hasil Rakit Ulang</h3>
                <p className="text-xs text-stone-500">{formatNumber(doc.output_quantity ?? outputs.reduce((t, o) => t + o.quantity, 0))} unit masuk stok layak jual</p>
              </div>
              {outputs.length ? (
                <ul className="divide-y divide-stone-100">
                  {outputs.map((output) => (
                    <li key={output.id} className="flex items-center gap-4 px-4 py-3 sm:px-5">
                      <div className="min-w-0 flex-1">
                        {output.product ? (
                          <Link href={`/products/detail?id=${output.product.id}`} className="text-sm font-medium text-ink underline-offset-4 hover:underline">
                            {output.product.name}
                          </Link>
                        ) : (
                          <span className="text-sm text-stone-400">Barang dihapus</span>
                        )}
                        {output.product ? (
                          <div className="mt-1">
                            <Sku value={output.product.sku} />
                          </div>
                        ) : null}
                      </div>
                      <p className="text-sm">
                        <span className="font-semibold text-emerald-700 tabular">+{formatNumber(output.quantity)}</span> <span className="text-xs text-stone-400">{output.product?.unit}</span>
                      </p>
                    </li>
                  ))}
                </ul>
              ) : (
                <p className="px-4 pb-4 text-sm text-stone-500 sm:px-5">Belum ada hasil.</p>
              )}
            </div>
          ) : null}
        </Card>

        <Card className="h-fit">
          <CardHeader title="Status Dokumen" />
          <CardBody className="space-y-5">
            <ApprovalStatus doc={doc} />
            {doc.is_editable ? <Blockers items={doc.posting_blockers} /> : null}
            <dl className="space-y-3">
              <InfoRow label="Diambil dari">
                <Badge tone={doc.is_from_damaged ? "danger" : "neutral"}>{doc.bucket_label}</Badge>
              </InfoRow>
              <InfoRow label="Tindakan">{doc.action_label}</InfoRow>
              {doc.supplier ? <InfoRow label="Pemasok tujuan">{doc.supplier.name}</InfoRow> : null}
              {doc.warehouse ? <InfoRow label="Gudang">{doc.warehouse.name}</InfoRow> : null}
              <InfoRow label="Dibuat oleh">{doc.user?.name ?? "-"}</InfoRow>
            </dl>
            {!doc.leaves_the_warehouse ? (
              <p className="flex items-start gap-2 rounded-xl bg-emerald-50 px-3 py-2.5 text-[11px] leading-relaxed text-emerald-800 ring-1 ring-inset ring-emerald-200">
                <Icons.info className="mt-px size-3.5 shrink-0" aria-hidden="true" />
                <span>{doc.posted_summary} Barangnya tetap di gudang.</span>
              </p>
            ) : (
              <p className="flex items-start gap-2 rounded-xl bg-stone-50 px-3 py-2.5 text-[11px] leading-relaxed text-stone-600 ring-1 ring-inset ring-stone-200">
                <Icons.info className="mt-px size-3.5 shrink-0" aria-hidden="true" />
                <span>
                  {doc.posted_summary} {doc.is_posted ? "Unitnya sudah keluar dari gudang." : "Unitnya akan keluar dari gudang."}
                </span>
              </p>
            )}
            {doc.note ? <p className="border-t border-line pt-4 text-xs leading-relaxed text-stone-500">{doc.note}</p> : null}
          </CardBody>
        </Card>
      </div>

      {doc.tracks_supplier_return ? <SupplierReturn key={`${doc.return_status}-${doc.shipped_at}-${doc.closed_at}`} doc={doc} overdue={Boolean(data.returnOverdue)} /> : null}
    </div>
  );
}

export function DisposalSheetBody({ id }: { id: string }) {
  const { data, error, refetch, isLoading } = useDisposal(id);
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-2">
        <DisposalActions doc={data.disposal} />
      </div>
      <DisposalBody data={data} compact />
    </div>
  );
}
