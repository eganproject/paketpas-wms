"use client";

import { useMemo, useState, type FormEvent } from "react";
import { ProductPicker } from "@/components/adjustments/product-picker";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { Button } from "@/components/ui/button";
import { Modal } from "@/components/ui/dialog";
import { ErrorState, Skeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { DateInput, Input, Textarea } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { Select } from "@/components/ui/select";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { toFormData } from "@/lib/api";
import { formatRupiah } from "@/lib/format";
import type { CatalogItem, Claim, ClaimAccount, ClaimDraft, ClaimItem, ClaimPrefill } from "./types";

type Source = { kind: string; id: number } | { order?: string } | null;

interface Row {
  product_id: number | null;
  description: string;
  quantity: string;
  unit_value: string;
}

function toRows(items: ClaimItem[]): Row[] {
  return items.map((i) => ({
    product_id: i.product_id,
    description: i.description ?? "",
    quantity: String(i.quantity ?? 1),
    unit_value: i.unit_value === undefined || i.unit_value === null ? "" : String(Math.round(Number(i.unit_value))),
  }));
}

/** Formulir klaim baru: isian awal dari kejadian "Perlu Diklaim" atau kosong. */
export function NewClaimModal({ source, onClose }: { source: Source; onClose: () => void }) {
  const query = source && "kind" in source ? { kind: source.kind, id: String(source.id) } : source && "order" in source && source.order ? { order: source.order } : {};
  const { data, error, refetch } = useAdminPage<ClaimPrefill>("/admin/claims/prefill", query);

  if (error) {
    return (
      <Modal open onOpenChange={(o) => !o && onClose()} title="Klaim baru">
        <ErrorState error={error} onRetry={() => refetch()} />
      </Modal>
    );
  }
  if (!data) {
    return (
      <Modal open onOpenChange={(o) => !o && onClose()} title="Klaim baru" size="lg">
        <div className="space-y-3 pb-2">
          <Skeleton className="h-10" />
          <Skeleton className="h-10" />
          <Skeleton className="h-24" />
        </div>
      </Modal>
    );
  }

  return (
    <ClaimFormModal
      title="Klaim baru"
      description="Simpan dulu sebagai persiapan, lengkapi bukti, lalu catat saat klaim sudah diajukan ke marketplace/kurir."
      draft={data.draft}
      items={data.items}
      products={data.products}
      typeLabels={data.typeLabels}
      partyLabels={data.partyLabels}
      accounts={data.accounts}
      onClose={onClose}
    />
  );
}

/** Ubah klaim yang masih persiapan/diajukan. */
export function EditClaimModal({
  claim,
  products,
  typeLabels,
  partyLabels,
  accounts,
  onClose,
}: {
  claim: Claim;
  products: CatalogItem[];
  typeLabels: Record<string, string>;
  partyLabels: Record<string, string>;
  accounts: ClaimAccount[];
  onClose: () => void;
}) {
  return (
    <ClaimFormModal
      title={`Ubah klaim ${claim.code}`}
      claimId={claim.id}
      draft={claim}
      items={claim.items ?? []}
      products={products}
      typeLabels={typeLabels}
      partyLabels={partyLabels}
      accounts={accounts}
      onClose={onClose}
    />
  );
}

function ClaimFormModal({
  title,
  description,
  claimId,
  draft,
  items,
  products,
  typeLabels,
  partyLabels,
  accounts,
  onClose,
}: {
  title: string;
  description?: string;
  claimId?: number;
  draft: ClaimDraft;
  items: ClaimItem[];
  products: CatalogItem[];
  typeLabels: Record<string, string>;
  partyLabels: Record<string, string>;
  accounts: ClaimAccount[];
  onClose: () => void;
}) {
  const { can } = useSession();
  const canValue = can("fields.selling_price");
  const [v, setV] = useState<ClaimDraft>({
    ...draft,
    incident_date: draft.incident_date?.slice(0, 10) ?? null,
    deadline_date: draft.deadline_date?.slice(0, 10) ?? null,
  });
  const [rows, setRows] = useState<Row[]>(toRows(items));
  const [amount, setAmount] = useState<string>(draft.claimed_amount === undefined || draft.claimed_amount === null ? "" : String(Math.round(Number(draft.claimed_amount))));
  const [amountTouched, setAmountTouched] = useState(claimId !== undefined);
  const [files, setFiles] = useState<File[]>([]);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const action = useAdminAction({ onSuccess: onClose });

  const itemsTotal = useMemo(() => rows.reduce((sum, r) => sum + (Number(r.unit_value) || 0) * (Number(r.quantity) || 0), 0), [rows]);
  const shownAmount = amountTouched ? amount : amount || (itemsTotal ? String(itemsTotal) : "");

  const set = <K extends keyof ClaimDraft>(key: K, value: ClaimDraft[K]) => setV((prev) => ({ ...prev, [key]: value }));
  const setRow = (index: number, patch: Partial<Row>) => {
    setRows((prev) => prev.map((r, i) => (i === index ? { ...r, ...patch } : r)));
    if (!amountTouched) setAmount("");
  };
  const err = (key: string) => errors[key]?.[0];

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const body: Record<string, unknown> = {
      type: v.type,
      party: v.party,
      channel_account_id: v.channel_account_id ?? null,
      channel_order_id: v.channel_order_id ?? null,
      channel_return_id: v.channel_return_id ?? null,
      return_receipt_id: v.return_receipt_id ?? null,
      shipment_order_id: v.shipment_order_id ?? null,
      external_order_id: v.external_order_id ?? null,
      tracking_number: v.tracking_number ?? null,
      courier: v.courier ?? null,
      external_claim_ref: v.external_claim_ref ?? null,
      incident_date: v.incident_date ?? null,
      deadline_date: v.deadline_date ?? null,
      description: v.description ?? null,
      items: rows.map((r) => ({
        product_id: r.product_id,
        description: r.description || null,
        quantity: Number(r.quantity) || 1,
        ...(canValue ? { unit_value: r.unit_value || 0 } : {}),
      })),
    };
    if (canValue) body.claimed_amount = shownAmount === "" ? null : shownAmount;

    const options = { onError: (e: { errors?: Record<string, string[]> }) => setErrors(e.errors ?? {}) };
    if (claimId) {
      action.mutate({ method: "PUT", path: `/admin/claims/${claimId}`, body }, options);
    } else {
      if (files.length) body.files = files;
      action.mutate({ method: "POST", path: "/admin/claims", body: toFormData(body) }, options);
    }
  };

  return (
    <Modal
      open
      size="lg"
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title={title}
      description={description}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Batal
          </Button>
          <Button variant="primary" type="submit" form="claim-form" loading={action.isPending}>
            {claimId ? "Simpan" : "Buat klaim"}
          </Button>
        </>
      }
    >
      <form id="claim-form" onSubmit={submit} className="grid gap-3 sm:grid-cols-2">
        <Field label="Jenis klaim" required error={err("type")}>
          <Select value={v.type} onChange={(e) => set("type", e.target.value)} options={Object.entries(typeLabels).map(([value, label]) => ({ value, label }))} />
        </Field>
        <Field label="Diajukan ke" required error={err("party")}>
          <Select value={v.party} onChange={(e) => set("party", e.target.value)} options={Object.entries(partyLabels).map(([value, label]) => ({ value, label }))} />
        </Field>
        <Field label="Toko" error={err("channel_account_id")}>
          <Select
            value={v.channel_account_id ?? ""}
            placeholder="Tanpa toko (penjualan manual)"
            onChange={(e) => set("channel_account_id", e.target.value ? Number(e.target.value) : null)}
            options={accounts.map((a) => ({ value: a.id, label: a.name }))}
          />
        </Field>
        <Field label="No. pesanan" error={err("external_order_id")}>
          <Input value={v.external_order_id ?? ""} onChange={(e) => set("external_order_id", e.target.value)} maxLength={64} />
        </Field>
        <Field label="No. resi" error={err("tracking_number")}>
          <Input value={v.tracking_number ?? ""} onChange={(e) => set("tracking_number", e.target.value)} maxLength={100} className="font-mono" />
        </Field>
        <Field label="Kurir" error={err("courier")}>
          <Input value={v.courier ?? ""} onChange={(e) => set("courier", e.target.value)} maxLength={100} placeholder="Mis. J&T, SPX" />
        </Field>
        <Field label="Tanggal kejadian" error={err("incident_date")}>
          <DateInput value={v.incident_date ?? ""} onChange={(e) => set("incident_date", e.target.value || null)} />
        </Field>
        <Field label="Batas pengajuan klaim" hint="Lewat batas ini klaim biasanya ditolak." error={err("deadline_date")}>
          <DateInput value={v.deadline_date ?? ""} onChange={(e) => set("deadline_date", e.target.value || null)} />
        </Field>
        <Field label="No. tiket / banding" hint="Nomor dari marketplace atau kurir, bila sudah ada." error={err("external_claim_ref")} className="sm:col-span-2">
          <Input value={v.external_claim_ref ?? ""} onChange={(e) => set("external_claim_ref", e.target.value)} maxLength={100} />
        </Field>
        <Field label="Kronologi" error={err("description")} className="sm:col-span-2">
          <Textarea value={v.description ?? ""} onChange={(e) => set("description", e.target.value)} maxLength={2000} rows={3} />
        </Field>

        <div className="space-y-2 sm:col-span-2">
          <div className="flex items-center justify-between">
            <p className="text-[13px] font-medium text-ink">Barang yang diklaim</p>
            <Button variant="ghost" size="sm" onClick={() => setRows((r) => [...r, { product_id: null, description: "", quantity: "1", unit_value: "" }])}>
              <Icons.plus /> Tambah baris
            </Button>
          </div>
          {rows.length === 0 ? <p className="text-xs text-stone-500">Opsional. Isi bila klaim untuk sebagian barang.</p> : null}
          {rows.map((row, index) => (
            <div key={index} className="grid gap-2 rounded-lg border border-line p-2 sm:grid-cols-[minmax(0,1fr)_5rem_9.5rem_2rem] sm:items-start">
              <div className="space-y-1.5">
                <ProductPicker
                  products={products}
                  value={row.product_id}
                  ariaLabel={`Barang baris ${index + 1}`}
                  placeholder="Pilih barang (opsional)…"
                  onChange={(p) => setRow(index, { product_id: p?.id ?? null, description: p && !row.description ? p.name : row.description })}
                />
                <Input value={row.description} onChange={(e) => setRow(index, { description: e.target.value })} placeholder="Keterangan" maxLength={255} aria-label={`Keterangan baris ${index + 1}`} />
              </div>
              <Input type="number" min={1} value={row.quantity} onChange={(e) => setRow(index, { quantity: e.target.value })} aria-label={`Jumlah baris ${index + 1}`} className="text-right" />
              {canValue ? (
                <MoneyInput value={row.unit_value} onValueChange={(raw) => setRow(index, { unit_value: raw })} aria-label={`Nilai per barang baris ${index + 1}`} inputClassName="text-right" />
              ) : (
                <span />
              )}
              <Button variant="ghost" size="sm" aria-label={`Hapus baris ${index + 1}`} onClick={() => setRows((r) => r.filter((_, i) => i !== index))}>
                <Icons.trash />
              </Button>
            </div>
          ))}
          {err("items") ? <p className="text-xs font-medium text-red-600">{err("items")}</p> : null}
        </div>

        {canValue ? (
          <Field
            label="Nilai yang diklaim"
            hint={itemsTotal ? `Jumlah barang: ${formatRupiah(itemsTotal)}. Ubah bila marketplace memakai nilai lain.` : "Bawaan: total pesanan/dana retur."}
            error={err("claimed_amount")}
          >
            <MoneyInput
              value={shownAmount}
              onValueChange={(raw) => {
                setAmountTouched(true);
                setAmount(raw);
              }}
            />
          </Field>
        ) : null}

        {claimId ? null : (
          <Field
            label="Bukti"
            hint="Foto paket/label, video kemas atau unboxing, tangkapan layar chat. Bisa ditambah nanti. Maks. 50 MB per file."
            error={err("files") ?? Object.entries(errors).find(([k]) => k.startsWith("files."))?.[1]?.[0]}
            className={canValue ? "" : "sm:col-span-2"}
          >
            <Input type="file" multiple accept="image/*,video/*,application/pdf" onChange={(e) => setFiles(Array.from(e.target.files ?? []))} />
          </Field>
        )}
      </form>
    </Modal>
  );
}
