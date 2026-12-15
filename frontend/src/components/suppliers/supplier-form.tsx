"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Textarea } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import type { SupplierFormData } from "./types";

/** Form pemasok (admin/suppliers/partials/form.blade.php), untuk buat maupun ubah. */
export function SupplierForm({ data }: { data: SupplierFormData }) {
  const supplier = data.supplier ?? null;
  const action = useAdminAction();
  const form = useForm({
    name: supplier?.name ?? "",
    contact_name: supplier?.contact_name ?? "",
    phone: supplier?.phone ?? "",
    email: supplier?.email ?? "",
    address: supplier?.address ?? "",
    note: supplier?.note ?? "",
    is_active: supplier?.is_active ?? true,
  });

  return (
    <form
      noValidate
      className="grid grid-cols-1 gap-5 lg:grid-cols-3"
      onSubmit={(e) => {
        e.preventDefault();
        action.mutate(
          { method: supplier ? "PUT" : "POST", path: supplier ? `/admin/suppliers/${supplier.id}` : "/admin/suppliers", body: form.values },
          { onError: (error) => form.setErrors(error.errors) },
        );
      }}
    >
      <Card className="lg:col-span-2">
        <CardHeader title="Identitas Pemasok" />
        <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="Kode" hint="Dibuat otomatis oleh sistem.">
            <Input value={data.code} disabled className="font-mono" />
          </Field>
          <Field label="Nama Pemasok" required error={form.error("name")}>
            <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} placeholder="PT Sumber Otoparts" autoFocus maxLength={255} />
          </Field>
          <Field label="Nama Kontak" hint="Orang yang dihubungi di pemasok ini." error={form.error("contact_name")}>
            <Input value={form.values.contact_name} onChange={(e) => form.set("contact_name", e.target.value)} placeholder="Nama sales / PIC" />
          </Field>
          <Field label="Nomor Telepon" error={form.error("phone")}>
            <Input type="tel" inputMode="tel" value={form.values.phone} onChange={(e) => form.set("phone", e.target.value)} placeholder="08xxxxxxxxxx" maxLength={30} />
          </Field>
          <Field label="Email" error={form.error("email")}>
            <Input type="email" inputMode="email" value={form.values.email} onChange={(e) => form.set("email", e.target.value)} placeholder="sales@pemasok.com" />
          </Field>
          <Field label="Alamat" error={form.error("address")} className="sm:col-span-2">
            <Textarea rows={2} value={form.values.address} onChange={(e) => form.set("address", e.target.value)} placeholder="Alamat lengkap pemasok" maxLength={1000} />
          </Field>
          <Field label="Catatan" error={form.error("note")} className="sm:col-span-2">
            <Input value={form.values.note} onChange={(e) => form.set("note", e.target.value)} placeholder="Termin pembayaran, jadwal kirim, dsb." maxLength={255} />
          </Field>
        </CardBody>
      </Card>

      <div className="space-y-5 lg:self-start">
        <Card>
          <CardHeader title="Status" />
          <CardBody>
            <div className="rounded-xl border border-line bg-stone-50/60 p-4">
              <Checkbox
                checked={form.values.is_active}
                onChange={(e) => form.set("is_active", e.target.checked)}
                label="Pemasok aktif"
                description="Pemasok nonaktif tidak muncul di dropdown dokumen baru."
              />
            </div>
            {form.error("is_active") ? (
              <p role="alert" className="mt-2 text-xs font-medium text-red-600">
                {form.error("is_active")}
              </p>
            ) : null}
          </CardBody>
        </Card>
        <div className="flex gap-2">
          <Button type="submit" variant="primary" className="flex-1" loading={action.isPending}>
            <Icons.check /> {supplier ? "Simpan Perubahan" : "Simpan Pemasok"}
          </Button>
          <Button asChild variant="secondary" className="flex-1">
            <Link href="/suppliers">Batal</Link>
          </Button>
        </div>
      </div>
    </form>
  );
}
