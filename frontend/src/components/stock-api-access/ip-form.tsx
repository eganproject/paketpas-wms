"use client";

import type { FormEvent } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Checkbox, Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";

export interface AllowedIp {
  id: number;
  ip_address: string;
  label: string | null;
  is_active: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

/** Form "Izinkan IP baru". */
export function CreateIpForm() {
  const form = useForm({ ip_address: "", label: "" });
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "POST", path: "/admin/stock-api-access", body: { ip_address: form.values.ip_address, label: form.values.label || null } },
      { onSuccess: () => form.reset({ ip_address: "", label: "" }), onError: (e) => form.setErrors(e.errors) },
    );
  };
  return (
    <form onSubmit={submit} noValidate className="grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)_auto] md:items-start">
      <Field label="Alamat IP" hint="Alamat IP server yang boleh membaca API stok, mis. server toko online Anda." error={form.error("ip_address")} required>
        <Input value={form.values.ip_address} onChange={(e) => form.set("ip_address", e.target.value)} placeholder="203.0.113.10" className="font-mono" inputMode="decimal" />
      </Field>
      <Field label="Keterangan" hint="Catatan untuk mengingat IP ini milik siapa." error={form.error("label")}>
        <Input value={form.values.label} onChange={(e) => form.set("label", e.target.value)} placeholder="Server pusat Surabaya" />
      </Field>
      <Button type="submit" loading={action.isPending} className="md:mt-6">
        <Icons.plus /> Izinkan IP
      </Button>
    </form>
  );
}

/** Ubah satu IP (padanan baris form di tabel Blade). */
export function EditIpForm({ ip, onSaved }: { ip: AllowedIp; onSaved?: () => void }) {
  const form = useForm({ ip_address: ip.ip_address, label: ip.label ?? "", is_active: ip.is_active });
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PUT", path: `/admin/stock-api-access/${ip.id}`, body: { ...form.values, label: form.values.label || null } },
      { onSuccess: (result) => (result.flash?.error ? undefined : onSaved?.()), onError: (e) => form.setErrors(e.errors) },
    );
  };
  return (
    <form onSubmit={submit} noValidate className="space-y-4" id={`update-ip-${ip.id}`}>
      <Field label="Alamat IP" error={form.error("ip_address")} required>
        <Input value={form.values.ip_address} onChange={(e) => form.set("ip_address", e.target.value)} className="font-mono" />
      </Field>
      <Field label="Keterangan" error={form.error("label")}>
        <Input value={form.values.label} onChange={(e) => form.set("label", e.target.value)} placeholder="Tanpa keterangan" />
      </Field>
      <div>
        <Checkbox
          checked={form.values.is_active}
          onChange={(e) => form.set("is_active", e.target.checked)}
          label="Aktif"
          description="Menonaktifkan IP lebih aman daripada menghapusnya bila akses hanya dihentikan sementara."
        />
        {form.error("is_active") ? (
          <p role="alert" className="mt-1 text-xs font-medium text-red-600">
            {form.error("is_active")}
          </p>
        ) : null}
      </div>
      <Button type="submit" loading={action.isPending}>
        <Icons.check /> Simpan
      </Button>
    </form>
  );
}
