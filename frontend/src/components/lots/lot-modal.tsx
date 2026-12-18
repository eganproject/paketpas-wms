"use client";

import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Modal } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { DateInput, Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import type { LotRow } from "./types";

/** Ubah kode batch / tanggal kedaluwarsa (LotController::update). Saldo tidak berubah. */
export function LotModal({ lot, onClose }: { lot: LotRow; onClose: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const form = useForm({ lot_code: lot.lot_code, expiry_date: lot.expiry_date ? String(lot.expiry_date).slice(0, 10) : "" });

  const save = () =>
    action.mutate(
      { method: "PUT", path: `/admin/lots/${lot.id}`, body: { ...form.values, expiry_date: form.values.expiry_date || null } },
      { onSuccess: onClose, onError: (e) => form.setErrors(e.errors) },
    );

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      size="sm"
      title={`Ubah batch ${lot.lot_code}`}
      description={lot.product ? `${lot.product.name}${lot.warehouse ? ` · ${lot.warehouse.name}` : ""}` : undefined}
      footer={
        <Button onClick={save} loading={action.isPending}>
          <Icons.save /> Simpan
        </Button>
      }
    >
      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault();
          save();
        }}
      >
        <Field label="Kode batch" required error={form.error("lot_code")} hint="Unik per barang per gudang.">
          <Input value={form.values.lot_code} onChange={(e) => form.set("lot_code", e.target.value.toUpperCase())} className="font-mono" maxLength={60} autoFocus />
        </Field>
        <Field label="Tanggal kedaluwarsa" error={form.error("expiry_date")} hint="Kosongkan bila barang ini tidak punya tanggal kedaluwarsa.">
          <DateInput value={form.values.expiry_date} onChange={(e) => form.set("expiry_date", e.target.value)} placeholder="Tidak ada" />
        </Field>
      </form>
    </Modal>
  );
}
