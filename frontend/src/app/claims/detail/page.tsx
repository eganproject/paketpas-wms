"use client";

import Link from "next/link";
import { useState } from "react";
import { BackLink } from "@/components/adjustments/shared";
import { MarketplaceMark, rupiah } from "@/components/channels/shared";
import { EditClaimModal } from "@/components/claims/claim-form";
import { STATUS_ACTIONS, STATUS_TONES, formatSize, type CatalogItem, type Claim, type ClaimAccount, type ClaimStatus } from "@/components/claims/types";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Modal } from "@/components/ui/dialog";
import { Alert, EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { DateInput, Input, Textarea } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { PageHeader, Section } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { toFormData } from "@/lib/api";
import { formatDate, formatDateTime, formatNumber, todayIso } from "@/lib/format";

interface ClaimShow {
  claim: Claim;
  order: {
    id: number;
    external_order_id: string;
    status: string;
    ordered_at: string | null;
    total_amount?: string | number | null;
    recon: {
      settlement_amount?: string | number | null;
      payout_amount?: string | number | null;
      payout_released_at: string | null;
      state: string | null;
      state_label: string | null;
    } | null;
  } | null;
  statusLabels: Record<string, string>;
  typeLabels: Record<string, string>;
  partyLabels: Record<string, string>;
  accounts: ClaimAccount[];
  products: CatalogItem[];
  journal: { id: number; code: string; date: string; total: number } | null;
  canCreate: boolean;
  canResolve: boolean;
}

export default function ClaimDetailPage() {
  const { id } = useQueryState();
  const { data, error, refetch, isLoading } = useAdminPage<ClaimShow>(id ? `/admin/claims/${id}` : null);

  if (!id) return <EmptyState title="Klaim tidak dipilih" description="Buka klaim dari halaman Klaim." />;
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  return <ClaimDetail data={data} />;
}

function ClaimDetail({ data }: { data: ClaimShow }) {
  const claim = data.claim;
  const { can } = useSession();
  const canValue = can("fields.selling_price");
  const confirm = useConfirm();
  const [editing, setEditing] = useState(false);
  const [moving, setMoving] = useState<ClaimStatus | null>(null);
  const [files, setFiles] = useState<File[]>([]);
  const [fileNote, setFileNote] = useState("");
  const [uploadKey, setUploadKey] = useState(0);
  const upload = useAdminAction({
    followRedirect: false,
    onSuccess: () => {
      setFiles([]);
      setFileNote("");
      setUploadKey((k) => k + 1);
    },
  });
  const remove = useAdminAction({ followRedirect: false });
  const destroy = useAdminAction();
  const editable = data.canCreate && (claim.status === "draft" || claim.status === "submitted");
  const attachments = claim.attachments ?? [];

  const deleteClaim = async () => {
    if (await confirm({ title: `Hapus klaim ${claim.code}?`, description: "Klaim dan semua buktinya dihapus permanen.", confirmLabel: "Hapus", danger: true })) {
      destroy.mutate({ method: "DELETE", path: `/admin/claims/${claim.id}` });
    }
  };

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/claims" label="Klaim" />}
        title={
          <span className="flex flex-wrap items-center gap-2">
            <span className="font-mono">{claim.code}</span>
            <Badge tone={STATUS_TONES[claim.status]}>{claim.status_label}</Badge>
          </span>
        }
        summary={`${claim.type_label} · ke ${claim.party_label}`}
        actions={
          <>
            {editable ? (
              <Button variant="secondary" onClick={() => setEditing(true)}>
                <Icons.pencil /> Ubah
              </Button>
            ) : null}
            {data.canCreate && (claim.status === "draft" || claim.status === "cancelled") ? (
              <Button variant="ghost" onClick={deleteClaim} loading={destroy.isPending}>
                <Icons.trash /> Hapus
              </Button>
            ) : null}
          </>
        }
      />

      {claim.is_overdue ? <Alert tone="danger">Batas pengajuan klaim ({formatDate(claim.deadline_date)}) sudah lewat. Segera ajukan, atau batalkan bila tidak jadi.</Alert> : null}
      {claim.status === "draft" && attachments.length === 0 ? (
        <Alert tone="warning">Belum ada bukti. Unggah foto paket/label, video kemas atau unboxing, dan tangkapan layar sebelum mengajukan klaim.</Alert>
      ) : null}

      {data.canResolve && claim.next_statuses.length > 0 ? (
        <Card className="flex flex-wrap items-center gap-2 p-3 sm:p-4">
          <span className="mr-1 text-sm text-stone-500">Perbarui status:</span>
          {claim.next_statuses.map((status) => (
            <Button key={status} size="sm" variant={claim.is_open && (status === "paid" || status === "submitted" || status === "approved") ? "primary" : "secondary"} onClick={() => setMoving(status)}>
              {actionLabel(claim.status, status)}
            </Button>
          ))}
        </Card>
      ) : null}

      <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <div className="space-y-5">
          <Card className="p-4">
            <dl className="grid grid-cols-2 gap-x-4 gap-y-3 text-sm sm:gap-x-6">
              <Info label="Toko">
                {claim.account ? (
                  <span className="inline-flex items-center gap-1">
                    <MarketplaceMark channel={claim.account.channel} /> {claim.account.name}
                  </span>
                ) : (
                  "-"
                )}
              </Info>
              <Info label="No. pesanan">
                <span className="font-mono">{claim.external_order_id ?? "-"}</span>
              </Info>
              <Info label="Resi · kurir">
                <span className="font-mono">{claim.tracking_number ?? "-"}</span>
                {claim.courier ? ` · ${claim.courier}` : ""}
              </Info>
              <Info label="No. tiket / banding">{claim.external_claim_ref ?? "-"}</Info>
              <Info label="Tanggal kejadian">{formatDate(claim.incident_date)}</Info>
              <Info label="Batas pengajuan">{claim.deadline_date ? formatDate(claim.deadline_date) : "-"}</Info>
              {canValue ? (
                <>
                  <Info label="Nilai diklaim">{rupiah(claim.claimed_amount)}</Info>
                  <Info label="Disetujui · diterima">
                    {claim.approved_amount === null || claim.approved_amount === undefined ? "-" : rupiah(claim.approved_amount)} ·{" "}
                    {claim.received_amount === null || claim.received_amount === undefined ? "-" : `${rupiah(claim.received_amount)} (${formatDate(claim.received_date)})`}
                  </Info>
                </>
              ) : null}
              {claim.channel_return ? (
                <Info label="Retur toko">
                  {claim.channel_return.external_return_id}
                  {claim.channel_return.tracking_number ? ` · resi retur ${claim.channel_return.tracking_number}` : ""}
                </Info>
              ) : null}
              {claim.return_receipt ? (
                <Info label="Dokumen retur gudang">
                  <Link href={`/returns/detail?id=${claim.return_receipt.id}`} className="font-mono text-brand-700 hover:underline">
                    {claim.return_receipt.code}
                  </Link>
                </Info>
              ) : null}
              {claim.description ? (
                <div className="col-span-2">
                  <dt className="text-xs text-stone-500">Kronologi</dt>
                  <dd className="mt-0.5 whitespace-pre-line text-ink">{claim.description}</dd>
                </div>
              ) : null}
              {claim.resolution_note ? (
                <div className="col-span-2">
                  <dt className="text-xs text-stone-500">Catatan keputusan</dt>
                  <dd className="mt-0.5 text-ink">{claim.resolution_note}</dd>
                </div>
              ) : null}
            </dl>
          </Card>

          <Section title="Barang yang diklaim">
            <Card className="divide-y divide-line">
              {(claim.items ?? []).length === 0 ? (
                <p className="p-4 text-sm text-stone-500">Tidak dirinci per barang.</p>
              ) : (
                claim.items!.map((item) => (
                  <div key={item.id} className="flex items-center justify-between gap-3 p-3 text-sm">
                    <div className="min-w-0">
                      <p className="truncate text-ink">{item.description ?? item.product?.name ?? "-"}</p>
                      {item.product ? <p className="font-mono text-xs text-stone-500">{item.product.sku}</p> : null}
                    </div>
                    <div className="shrink-0 text-right tabular">
                      <p>
                        {formatNumber(item.quantity)} {item.product?.unit ?? "pcs"}
                      </p>
                      {canValue && item.unit_value !== undefined ? <p className="text-xs text-stone-500">@ {rupiah(item.unit_value)}</p> : null}
                    </div>
                  </div>
                ))
              )}
            </Card>
          </Section>

          <Section title={`Bukti (${attachments.length})`}>
            <Card className="space-y-3 p-3 sm:p-4">
              {attachments.length > 0 ? (
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                  {attachments.map((file) => (
                    <div key={file.id} className="overflow-hidden rounded-lg border border-line">
                      <a href={file.url} target="_blank" rel="noreferrer" className="block bg-stone-50">
                        {file.kind === "photo" ? (
                          <img src={file.url} alt={file.original_name} className="h-36 w-full object-cover" loading="lazy" />
                        ) : file.kind === "video" ? (
                          <video src={file.url} controls preload="metadata" className="h-36 w-full bg-black object-contain" />
                        ) : (
                          <div className="flex h-36 items-center justify-center text-stone-400">
                            <Icons.fileText className="size-10" />
                          </div>
                        )}
                      </a>
                      <div className="flex items-start justify-between gap-2 p-2">
                        <div className="min-w-0 text-xs">
                          <p className="truncate font-medium text-ink" title={file.original_name}>
                            {file.original_name}
                          </p>
                          <p className="text-stone-500">
                            {file.kind_label} · {formatSize(file.size)} · {formatDateTime(file.created_at)}
                          </p>
                          {file.note ? <p className="text-stone-600">{file.note}</p> : null}
                        </div>
                        {data.canCreate && claim.is_open ? (
                          <Button
                            size="sm"
                            variant="ghost"
                            aria-label={`Hapus ${file.original_name}`}
                            onClick={async () => {
                              if (await confirm({ title: "Hapus bukti ini?", description: file.original_name, confirmLabel: "Hapus", danger: true })) {
                                remove.mutate({ method: "DELETE", path: `/admin/claims/${claim.id}/attachments/${file.id}` });
                              }
                            }}
                          >
                            <Icons.trash />
                          </Button>
                        ) : null}
                      </div>
                    </div>
                  ))}
                </div>
              ) : (
                <p className="text-sm text-stone-500">Belum ada bukti.</p>
              )}

              {data.canCreate ? (
                <form
                  className="grid gap-2 border-t border-line pt-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-end"
                  onSubmit={(e) => {
                    e.preventDefault();
                    if (!files.length) return;
                    upload.mutate({ method: "POST", path: `/admin/claims/${claim.id}/attachments`, body: toFormData({ files, note: fileNote || null }) });
                  }}
                >
                  <Field label="Tambah bukti">
                    <Input key={uploadKey} type="file" multiple accept="image/*,video/*,application/pdf" onChange={(e) => setFiles(Array.from(e.target.files ?? []))} />
                  </Field>
                  <Field label="Keterangan">
                    <Input value={fileNote} onChange={(e) => setFileNote(e.target.value)} maxLength={255} placeholder="Mis. video kemas, foto label" />
                  </Field>
                  <Button type="submit" variant="secondary" loading={upload.isPending} disabled={!files.length}>
                    <Icons.upload /> Unggah
                  </Button>
                  <p className="text-xs text-stone-500 sm:col-span-3">Foto, video kemas/unboxing (MP4/MOV), atau PDF. Maks. 50 MB per file, 10 file sekali unggah.</p>
                </form>
              ) : null}
            </Card>
          </Section>
        </div>

        <div className="space-y-5">
          {data.order ? (
            <Section title="Pesanan & dana">
              <Card className="space-y-2 p-4 text-sm">
                <p>
                  <span className="font-mono">{data.order.external_order_id}</span> · {data.order.status}
                </p>
                {canValue && data.order.total_amount !== undefined ? <Row label="Total pesanan" value={rupiah(data.order.total_amount)} /> : null}
                {data.order.recon ? (
                  <>
                    <Row label="Dana seharusnya" value={data.order.recon.settlement_amount == null ? "Belum ada" : rupiah(data.order.recon.settlement_amount)} />
                    <Row
                      label="Dana cair"
                      value={data.order.recon.payout_amount == null ? "Belum cair" : `${rupiah(data.order.recon.payout_amount)} (${formatDate(data.order.recon.payout_released_at)})`}
                    />
                    {data.order.recon.state_label ? <Badge tone="info">{data.order.recon.state_label}</Badge> : null}
                    <Link href={`/channels/settlements?search=${encodeURIComponent(data.order.external_order_id)}`} className="block text-xs text-brand-700 hover:underline">
                      Buka Rekonsiliasi Dana
                    </Link>
                  </>
                ) : null}
              </Card>
            </Section>
          ) : null}

          {data.journal ? (
            <Section title="Jurnal">
              <Card className="p-4 text-sm">
                <Link href={`/journals/detail?id=${data.journal.id}`} className="font-mono text-brand-700 hover:underline">
                  {data.journal.code}
                </Link>
                <p className="text-xs text-stone-500">
                  {formatDate(data.journal.date)}
                  {canValue ? ` · ${rupiah(data.journal.total)}` : ""}
                </p>
              </Card>
            </Section>
          ) : null}

          <Section title="Riwayat">
            <Card className="p-4">
              <ol className="space-y-3 text-sm">
                {(claim.events ?? []).map((event) => (
                  <li key={event.id} className="border-l-2 border-line pl-3">
                    <p className="font-medium text-ink">{event.to_label ?? "Catatan"}</p>
                    {event.note ? <p className="text-stone-600">{event.note}</p> : null}
                    <p className="text-xs text-stone-500">
                      {formatDateTime(event.created_at)}
                      {event.user ? ` · ${event.user.name}` : ""}
                    </p>
                  </li>
                ))}
              </ol>
            </Card>
          </Section>
        </div>
      </div>

      {editing ? (
        <EditClaimModal claim={claim} products={data.products} typeLabels={data.typeLabels} partyLabels={data.partyLabels} accounts={data.accounts} onClose={() => setEditing(false)} />
      ) : null}
      {moving ? <StatusModal claim={claim} to={moving} canValue={canValue} onClose={() => setMoving(null)} /> : null}
    </div>
  );
}

function StatusModal({ claim, to, canValue, onClose }: { claim: Claim; to: ClaimStatus; canValue: boolean; onClose: () => void }) {
  const action = useAdminAction({ followRedirect: false, onSuccess: onClose });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [note, setNote] = useState("");
  const [ref, setRef] = useState(claim.external_claim_ref ?? "");
  const base = claim.approved_amount ?? claim.claimed_amount;
  const [approved, setApproved] = useState(base == null ? "" : String(Math.round(Number(claim.claimed_amount ?? 0))));
  const [received, setReceived] = useState(base == null ? "" : String(Math.round(Number(base))));
  const [receivedDate, setReceivedDate] = useState(todayIso());
  const err = (k: string) => errors[k]?.[0];
  const needsNote = to === "rejected" || to === "cancelled";

  return (
    <Modal
      open
      size="sm"
      onOpenChange={(o) => !o && onClose()}
      title={actionLabel(claim.status, to)}
      description={`Klaim ${claim.code}`}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Batal
          </Button>
          <Button
            variant={to === "rejected" || to === "cancelled" ? "danger" : "primary"}
            loading={action.isPending}
            onClick={() =>
              action.mutate(
                {
                  method: "PUT",
                  path: `/admin/claims/${claim.id}/status`,
                  body: {
                    status: to,
                    note: note || null,
                    external_claim_ref: to === "submitted" ? ref || null : undefined,
                    approved_amount: to === "approved" && canValue ? approved || null : undefined,
                    received_amount: to === "paid" && canValue ? received || null : undefined,
                    received_date: to === "paid" ? receivedDate : undefined,
                  },
                },
                { onError: (e) => setErrors(e.errors ?? {}) },
              )
            }
          >
            Simpan
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        {to === "submitted" ? (
          <Field label="No. tiket / banding" hint="Nomor pengajuan dari Seller Centre atau kurir." error={err("external_claim_ref")}>
            <Input value={ref} onChange={(e) => setRef(e.target.value)} maxLength={100} />
          </Field>
        ) : null}
        {to === "approved" && canValue ? (
          <Field label="Nilai disetujui" error={err("approved_amount")}>
            <MoneyInput value={approved} onValueChange={setApproved} />
          </Field>
        ) : null}
        {to === "paid" ? (
          <>
            {canValue ? (
              <Field label="Dana diterima" hint="Dana kompensasi yang masuk ke saldo penjual atau rekening." error={err("received_amount")}>
                <MoneyInput value={received} onValueChange={setReceived} />
              </Field>
            ) : (
              <p className="text-sm text-stone-600">Dana dicatat sebesar nilai yang disetujui.</p>
            )}
            <Field label="Tanggal dana masuk" error={err("received_date")}>
              <DateInput value={receivedDate} onChange={(e) => setReceivedDate(e.target.value)} />
            </Field>
          </>
        ) : null}
        <Field label={needsNote ? (to === "rejected" ? "Alasan ditolak" : "Alasan dibatalkan") : "Catatan"} required={needsNote} error={err("note") ?? err("status")}>
          <Textarea value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} rows={2} />
        </Field>
      </div>
    </Modal>
  );
}

/** Membuka lagi klaim yang sudah selesai diberi label sendiri. */
function actionLabel(from: ClaimStatus, to: ClaimStatus): string {
  if (from === "rejected" && to === "submitted") return "Ajukan banding";
  if (from === "cancelled" && to === "draft") return "Buka lagi";
  if (from === "paid" && to === "approved") return "Buka lagi (salah catat dana)";
  return STATUS_ACTIONS[to];
}

function Info({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div>
      <dt className="text-xs text-stone-500">{label}</dt>
      <dd className="mt-0.5 text-ink">{children}</dd>
    </div>
  );
}

function Row({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <p className="flex justify-between gap-3">
      <span className="text-stone-500">{label}</span>
      <span className="tabular text-right">{value}</span>
    </p>
  );
}
