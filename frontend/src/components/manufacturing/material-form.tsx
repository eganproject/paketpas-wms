"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { NumberInput } from "./kit";
import type { MaterialFormData } from "./types";

export function MaterialForm({ data }: { data: MaterialFormData }) {
  const material = data.material;
  const action = useAdminAction();
  const form = useForm({
    code: material?.code ?? "",
    name: material?.name ?? "",
    category: material?.category ?? "",
    unit: material?.unit ?? "m",
    min_stock: String(material?.min_stock ?? 0),
    note: material?.note ?? "",
    is_active: material?.is_active ?? true,
  });
  const unitOptions = [...data.units, ...(material && !data.units.some((u) => u.value === material.unit) ? [{ value: material.unit, label: material.unit }] : [])];

  return (
    <form
      noValidate
      className="grid grid-cols-1 gap-5 lg:grid-cols-3"
      onSubmit={(e) => {
        e.preventDefault();
        action.mutate(
          { method: material ? "PUT" : "POST", path: material ? `/admin/materials/${material.id}` : "/admin/materials", body: form.values },
          { onError: (error) => form.setErrors(error.errors) },
        );
      }}
    >
      <Card className="lg:col-span-2">
        <CardHeader title="Data Bahan" />
        <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="Kode" hint={material ? undefined : `Kosongkan untuk kode otomatis (${data.code}).`} error={form.error("code")}>
            <Input value={form.values.code} onChange={(e) => form.set("code", e.target.value)} placeholder={data.code} className="font-mono" maxLength={50} />
          </Field>
          <Field label="Nama Bahan" required error={form.error("name")}>
            <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} placeholder="Kain katun toyobo hitam" autoFocus maxLength={255} />
          </Field>
          <Field label="Kategori" hint="Mis. Kain, Benang, Aksesoris, Kemasan." error={form.error("category")}>
            <Input value={form.values.category} onChange={(e) => form.set("category", e.target.value)} list="material-categories" maxLength={100} />
          </Field>
          <datalist id="material-categories">
            {data.categories.map((c) => (
              <option key={c} value={c} />
            ))}
          </datalist>
          <Field label="Satuan" required hint={material ? "Tidak bisa diganti setelah ada riwayat stok." : "Satuan stok, pembelian, dan resep."} error={form.error("unit")}>
            <Select value={form.values.unit} onChange={(e) => form.set("unit", e.target.value)} options={unitOptions} />
          </Field>
          <Field label="Stok Minimum" hint="Tandai menipis bila saldo di bawah angka ini. Boleh desimal." error={form.error("min_stock")}>
            <NumberInput value={form.values.min_stock} onChange={(v) => form.set("min_stock", v)} />
          </Field>
          <Field label="Catatan" error={form.error("note")}>
            <Input value={form.values.note} onChange={(e) => form.set("note", e.target.value)} maxLength={255} />
          </Field>
        </CardBody>
      </Card>
      <div className="space-y-5 lg:self-start">
        <Card>
          <CardHeader title="Status" />
          <CardBody>
            <Checkbox checked={form.values.is_active} onChange={(e) => form.set("is_active", e.target.checked)} label="Bahan aktif" description="Bahan nonaktif tidak muncul di PO, resep, dan produksi baru." />
          </CardBody>
        </Card>
        <div className="flex gap-2">
          <Button type="submit" variant="primary" className="flex-1" loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
          <Button asChild variant="secondary" className="flex-1">
            <Link href="/materials">Batal</Link>
          </Button>
        </div>
      </div>
    </form>
  );
}
