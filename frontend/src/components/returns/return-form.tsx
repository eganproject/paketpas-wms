"use client";

/** Form penerimaan retur (admin/returns/partials/form), untuk buat dan ubah. */

import { defaultWarehouseId, WarehouseField, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { LineEditor, blankRow, makeRow, returnPayload, type LineProduct, type LineRow } from "@/components/adjustments/line-editor";
import { isoDate, useAdminRedirect } from "@/components/adjustments/shared";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Input, Select, Textarea, DateInput } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";
import { ResiLookup } from "./resi-lookup";
import type { ReturnReceipt } from "./types";

export interface ReturnFormData {
  return: ReturnReceipt | null;
  code: string;
  products: LineProduct[];
  marketplaces: string[];
  reasons: string[];
  defaultType: "regular" | "marketplace";
  warehouses?: WarehouseOption[];
}

const TYPES = [
  { value: "marketplace", icon: Icons.store, label: "Marketplace", description: "Retur dari Shopee, Tokopedia, dan sejenisnya. Resi wajib discan." },
  { value: "regular", icon: Icons.package, label: "Non-marketplace", description: "Retur dari pelanggan atau bengkel langsung." },
] as const;

export function ReturnForm({ data }: { data: ReturnFormData }) {
  const { can, setting } = useSession();
  const confirm = useConfirm();
  const go = useAdminRedirect();
  const doc = data.return;
  const form = useForm({
    type: doc?.type ?? data.defaultType,
    date: doc ? isoDate(doc.date) : todayIso(),
    warehouse_id: doc?.warehouse_id ? String(doc.warehouse_id) : defaultWarehouseId(data.warehouses),
    sender: doc?.sender ?? "",
    reference: doc?.reference ?? "",
    marketplace: doc?.marketplace ?? "",
    reason: doc?.reason ?? "",
    note: doc?.note ?? "",
    tracking_number: doc?.tracking_number ?? "",
  });
  const [rows, setRows] = useState<LineRow[]>(() =>
    doc?.items?.length
      ? doc.items.map((i) =>
          makeRow({
            product_id: i.product_id,
            quantity: i.quantity,
            damaged: i.damaged_quantity,
            missing: Math.max(0, i.quantity - i.good_quantity - i.damaged_quantity),
            note: i.note ?? "",
            lot_code: i.lot_code ?? "",
            expiry_date: i.expiry_date ? String(i.expiry_date).slice(0, 10) : "",
          }),
        )
      : [blankRow()],
  );
  const [pressed, setPressed] = useState<"draft" | "submit" | null>(null);
  const action = useAdminAction({
    followRedirect: false,
    onSuccess: (result) => go(result.redirect),
    onError: (error) => form.setErrors(error.errors ?? {}),
  });

  const type = form.values.type;
  const tracking = form.values.tracking_number.trim();
  const needsScan = type === "marketplace" || tracking !== "";
  const approver = can("returns.approve");

  const save = async (submit: boolean) => {
    if (submit && approver) {
      const ok = await confirm({ title: "Simpan dan setujui sekarang?", description: "Stok bertambah sekarang dan dokumen tidak bisa dibatalkan.", confirmLabel: "Ya, simpan" });
      if (!ok) return;
    }
    setPressed(submit ? "submit" : "draft");
    form.setErrors({});
    const v = form.values;
    action.mutate({
      method: doc ? "PUT" : "POST",
      path: doc ? `/admin/returns/${doc.id}` : "/admin/returns",
      body: {
        type: v.type,
        date: v.date,
        warehouse_id: v.warehouse_id || null,
        sender: v.sender,
        reference: v.reference || null,
        // Blade hanya mengirim marketplace bila jenisnya marketplace.
        ...(v.type === "marketplace" ? { marketplace: v.marketplace || null } : {}),
        reason: v.reason || null,
        note: v.note || null,
        tracking_number: v.tracking_number || null,
        items: returnPayload(rows),
        ...(submit ? { submit: 1 } : {}),
      },
    });
  };

  return (
    <form
      className="space-y-5"
      noValidate
      onSubmit={(e) => {
        e.preventDefault();
        void save(false);
      }}
    >
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div className="min-w-0 space-y-5 lg:col-span-2">
          <Card>
            <CardHeader title="Asal Retur" description="Menentukan data apa saja yang wajib diisi dan bagaimana resinya diverifikasi." />
            <CardBody>
              <div role="radiogroup" aria-label="Asal retur" className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {TYPES.map((option) => {
                  const active = type === option.value;
                  const Icon = option.icon;
                  return (
                    <label
                      key={option.value}
                      className={cn(
                        "relative flex cursor-pointer items-start gap-3 rounded-xl border p-3.5 transition focus-within:ring-2 focus-within:ring-stone-400",
                        active ? "border-ink bg-white ring-1 ring-ink" : "border-line hover:border-stone-300 hover:bg-stone-50",
                      )}
                    >
                      <input type="radio" name="type" value={option.value} checked={active} onChange={() => form.set("type", option.value)} className="sr-only" />
                      <span className={cn("mt-0.5 inline-flex size-9 shrink-0 items-center justify-center rounded-lg", active ? "bg-ink text-white" : "bg-stone-100 text-stone-700")}>
                        <Icon className="size-4" aria-hidden="true" />
                      </span>
                      <span className="min-w-0">
                        <span className="block text-sm font-semibold text-ink">{option.label}</span>
                        <span className="block text-xs text-stone-500">{option.description}</span>
                      </span>
                    </label>
                  );
                })}
              </div>
              {form.error("type") ? <p className="mt-3 text-xs font-medium text-red-600">{form.error("type")}</p> : null}
            </CardBody>
          </Card>

          <Card>
            <CardHeader title="Informasi Dokumen" />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Nomor Dokumen" hint="Dibuat otomatis oleh sistem.">
                <Input value={data.code} disabled className="font-mono" />
              </Field>
              <Field label="Tanggal Terima" hint="Tanggal paket retur tiba di gudang." error={form.error("date")} required>
                <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
              </Field>
              <WarehouseField warehouses={data.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} hint="Gudang yang menerima paket retur." />
              <Field label="Pengirim" hint="Nama pembeli atau pihak yang mengembalikan barang." error={form.error("sender")} required>
                <Input value={form.values.sender} maxLength={255} placeholder="Nama pembeli atau pelanggan" onChange={(e) => form.set("sender", e.target.value)} />
              </Field>
              <Field label="Nomor Pesanan" hint="Nomor pesanan atau dokumen pengiriman asal." error={form.error("reference")}>
                <Input value={form.values.reference} className="font-mono" placeholder="OUT-202608-0001" onChange={(e) => form.set("reference", e.target.value)} />
              </Field>
              {type === "marketplace" ? (
                <Field label="Marketplace" error={form.error("marketplace")} required>
                  <Select
                    value={form.values.marketplace}
                    onChange={(e) => form.set("marketplace", e.target.value)}
                    placeholder="Pilih marketplace…"
                    options={data.marketplaces.map((m) => ({ value: m, label: m }))}
                  />
                </Field>
              ) : null}
              <Field label="Alasan Retur" hint="Alasan barang dikembalikan. Membantu melihat pola retur di kemudian hari." error={form.error("reason")} required={setting("returns.require_reason") === true}>
                <Select value={form.values.reason} onChange={(e) => form.set("reason", e.target.value)} placeholder="Pilih alasan…" options={data.reasons.map((r) => ({ value: r, label: r }))} />
              </Field>
              <Field label="Catatan" error={form.error("note")} className="sm:col-span-2">
                <Textarea rows={2} value={form.values.note} placeholder="Kondisi paket saat diterima, dsb. (opsional)" onChange={(e) => form.set("note", e.target.value)} />
              </Field>
            </CardBody>
          </Card>

          <Card>
            <CardHeader title="Resi Retur" description="Nomor pada paket yang dikembalikan. Nomor ini yang nanti harus discan." />
            <CardBody>
              <Field label="Nomor resi retur" error={form.error("tracking_number")} required={type === "marketplace"}>
                <Input
                  value={form.values.tracking_number}
                  className="font-mono uppercase"
                  placeholder="SPXID01234567890"
                  autoComplete="off"
                  onChange={(e) => form.set("tracking_number", e.target.value)}
                />
              </Field>
              <ResiLookup
                tracking={form.values.tracking_number}
                onApply={(items) => setRows(items.length ? items.map((i) => makeRow({ product_id: i.product_id, quantity: i.quantity, damaged: 0, missing: 0, note: i.note })) : [blankRow()])}
              />
              {type === "marketplace" ? (
                <p className="mt-3 flex items-start gap-2 rounded-xl bg-blue-50 p-3 text-xs leading-relaxed text-blue-800">
                  <Icons.shield className="mt-px size-3.5 shrink-0 text-blue-600" aria-hidden="true" />
                  Retur marketplace wajib memiliki nomor resi dan harus diverifikasi lewat scan sebelum barang diterima ke stok.
                </p>
              ) : tracking ? (
                <p className="mt-3 flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-[11px] leading-relaxed text-amber-800 ring-1 ring-inset ring-amber-200">
                  <Icons.key className="mt-px size-3.5 shrink-0" aria-hidden="true" />
                  Karena nomor resi diisi, dokumen ini juga wajib melewati scan resi sebelum diterima.
                </p>
              ) : (
                <p className="mt-3 flex items-start gap-2 rounded-xl bg-stone-50 p-3 text-[11px] leading-relaxed text-stone-500">
                  <Icons.info className="mt-px size-3.5 shrink-0 text-stone-400" aria-hidden="true" />
                  Kosongkan bila barang diantar langsung ke gudang tanpa kurir, dokumen bisa langsung diterima tanpa scan.
                </p>
              )}
            </CardBody>
          </Card>
        </div>

        <Card className="h-fit">
          <CardHeader title="Aksi" />
          <CardBody className="space-y-3">
            {needsScan ? (
              <Button type="submit" className="w-full" loading={action.isPending} disabled={action.isPending}>
                <Icons.search /> Simpan & Scan Resi
              </Button>
            ) : (
              <>
                <Can ability="returns.post">
                  <Button type="button" className="w-full" onClick={() => void save(true)} loading={action.isPending && pressed === "submit"} disabled={action.isPending}>
                    {approver ? <Icons.check /> : <Icons.clock />}
                    {approver ? "Simpan & Tambah Stok" : "Simpan & Ajukan"}
                  </Button>
                </Can>
                <Button type="submit" variant="secondary" className="w-full" loading={action.isPending && pressed === "draft"} disabled={action.isPending}>
                  <Icons.save /> Simpan sebagai Draft
                </Button>
              </>
            )}
            <Button asChild variant="ghost" className="w-full">
              <Link href="/returns">Batal</Link>
            </Button>
            <p className="flex items-start gap-2 rounded-xl bg-stone-50 p-3 text-[11px] leading-relaxed text-stone-500">
              <Icons.info className="mt-px size-3.5 shrink-0 text-stone-400" aria-hidden="true" />
              <span>
                Hanya barang berkondisi <span className="font-medium text-stone-700">layak jual</span> yang kembali menambah stok. Barang rusak tetap tercatat tetapi tidak masuk stok siap jual.
              </span>
            </p>
          </CardBody>
        </Card>
      </div>

      <LineEditor mode="return" products={data.products} rows={rows} onChange={setRows} error={form.error} errorKeys={Object.keys(form.errors)} withLots={setting("lots.method") !== undefined} />
    </form>
  );
}
