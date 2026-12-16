"use client";

/** Form penyesuaian stok (admin/adjustments/partials/form), untuk buat dan ubah. */

import { defaultWarehouseId, WarehouseField, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Input, Select, Textarea, DateInput } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { todayIso } from "@/lib/format";
import type { Adjustment } from "./adjustment-detail";
import { LineEditor, adjustmentPayload, blankRow, makeRow, type LineProduct, type LineRow } from "./line-editor";
import { isoDate, useAdminRedirect } from "./shared";

export interface AdjustmentFormData {
  adjustment: Adjustment | null;
  code: string;
  products: LineProduct[];
  reasons: string[];
  warehouses?: WarehouseOption[];
  /** product_id => warehouse_id => saldo; kosong bila hanya satu gudang. */
  warehouse_stocks?: Record<string, Record<string, { stock: number; damaged_stock: number }>> | [];
}

export const ADJUSTMENT_BUCKETS = [
  { value: "good", label: "Stok layak jual" },
  { value: "damaged", label: "Stok karantina" },
];

export function AdjustmentForm({ data }: { data: AdjustmentFormData }) {
  const { can, setting } = useSession();
  const confirm = useConfirm();
  const go = useAdminRedirect();
  const adjustment = data.adjustment;
  const balances = data.warehouse_stocks && !Array.isArray(data.warehouse_stocks) ? data.warehouse_stocks : null;
  const form = useForm({
    date: adjustment ? isoDate(adjustment.date) : todayIso(),
    warehouse_id: adjustment?.warehouse_id ? String(adjustment.warehouse_id) : defaultWarehouseId(data.warehouses),
    bucket: adjustment?.bucket || "good",
    reason: adjustment?.reason ?? "",
    note: adjustment?.note ?? "",
  });
  const [rows, setRows] = useState<LineRow[]>(() =>
    adjustment?.items?.length ? adjustment.items.map((i) => makeRow({ product_id: i.product_id, actual: i.actual_quantity, note: i.note ?? "" })) : [blankRow()],
  );
  const [pressed, setPressed] = useState<"draft" | "submit" | null>(null);
  const action = useAdminAction({
    followRedirect: false,
    onSuccess: (result) => go(result.redirect),
    onError: (error) => form.setErrors(error.errors ?? {}),
  });
  const approver = can("adjustments.approve");

  const save = async (submit: boolean) => {
    if (submit && approver) {
      const ok = await confirm({ title: "Simpan dan terapkan sekarang?", description: "Saldo stok langsung diubah dan dokumen tidak bisa dibatalkan.", confirmLabel: "Ya, simpan" });
      if (!ok) return;
    }
    setPressed(submit ? "submit" : "draft");
    form.setErrors({});
    action.mutate({
      method: adjustment ? "PUT" : "POST",
      path: adjustment ? `/admin/adjustments/${adjustment.id}` : "/admin/adjustments",
      body: { ...form.values, note: form.values.note || null, items: adjustmentPayload(rows), ...(submit ? { submit: 1 } : {}) },
    });
  };

  // Saldo tercatat mengikuti gudang terpilih.
  const products: LineProduct[] = balances
    ? data.products.map((p) => {
        const b = balances[String(p.id)]?.[form.values.warehouse_id];
        return { ...p, stock: b?.stock ?? 0, damaged_stock: b?.damaged_stock ?? 0, available_stock: b?.stock ?? 0 };
      })
    : data.products;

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
        <Card className="lg:col-span-2">
          <CardHeader title="Informasi Dokumen" description="Catat alasan penyesuaian agar selisihnya bisa ditelusuri kemudian." />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Nomor Dokumen" hint="Dibuat otomatis oleh sistem.">
              <Input value={data.code} disabled className="font-mono" />
            </Field>
            <Field label="Tanggal Hitung" hint="Tanggal stok dihitung fisik. Selisih dicatat pada tanggal ini." error={form.error("date")} required>
              <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
            </Field>
            <WarehouseField warehouses={data.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} hint="Gudang yang dihitung. Saldo tercatat di bawah adalah saldo gudang ini." />
            <Field
              label="Saldo yang Dikoreksi"
              hint="Stok layak jual, atau stok karantina bila angka barang rusak yang tercatat tidak sesuai kenyataan."
              error={form.error("bucket")}
              required
              className="sm:col-span-2"
            >
              <Select value={form.values.bucket} onChange={(e) => form.set("bucket", e.target.value)} options={ADJUSTMENT_BUCKETS} />
            </Field>
            <Field label="Alasan Penyesuaian" hint="Penyebab stok perlu dikoreksi, mis. salah hitung atau barang hilang." error={form.error("reason")} required className="sm:col-span-2">
              <Select value={form.values.reason} onChange={(e) => form.set("reason", e.target.value)} placeholder="Pilih alasan…" options={data.reasons.map((r) => ({ value: r, label: r }))} />
            </Field>
            <Field label="Catatan" error={form.error("note")} className="sm:col-span-2" required={setting("adjustments.require_note") === true}>
              <Textarea rows={2} value={form.values.note} placeholder="Siapa yang menghitung, lokasi rak, dsb. (opsional)" onChange={(e) => form.set("note", e.target.value)} />
            </Field>
          </CardBody>
        </Card>

        <Card className="h-fit">
          <CardHeader title="Aksi" />
          <CardBody className="space-y-3">
            <Can ability="adjustments.post">
              <Button type="button" className="w-full" onClick={() => void save(true)} loading={action.isPending && pressed === "submit"} disabled={action.isPending}>
                {approver ? <Icons.check /> : <Icons.clock />}
                {approver ? "Simpan & Ubah Stok" : "Simpan & Ajukan"}
              </Button>
            </Can>
            <Button type="submit" variant="secondary" className="w-full" loading={action.isPending && pressed === "draft"} disabled={action.isPending}>
              <Icons.save /> Simpan sebagai Draft
            </Button>
            <Button asChild variant="ghost" className="w-full">
              <Link href="/adjustments">Batal</Link>
            </Button>
            <p className="flex items-start gap-2 rounded-xl bg-stone-50 p-3 text-[11px] leading-relaxed text-stone-500">
              <Icons.info className="mt-px size-3.5 shrink-0 text-stone-400" aria-hidden="true" />
              Stok baru berubah setelah dokumen disetujui. Selisihnya dicatat di kartu stok tiap barang, jadi penyesuaian tetap bisa ditelusuri.
            </p>
          </CardBody>
        </Card>
      </div>

      <LineEditor mode="adjustment" products={products} rows={rows} onChange={setRows} bucket={form.values.bucket} error={form.error} errorKeys={Object.keys(form.errors)} />
    </form>
  );
}
