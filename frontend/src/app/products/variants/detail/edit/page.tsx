"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/products/back-link";
import type { ProductGroupData } from "@/components/products/group";
import { ImagePicker } from "@/components/products/image-picker";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Alert, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Textarea } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { toFormData } from "@/lib/api";
import type { ValidationErrors } from "@/lib/types";

const first = (errors: ValidationErrors, key: string) => errors[key]?.[0];

export default function ProductGroupEditPage() {
  const { id } = useQueryState();
  const { data, error, refetch } = useAdminPage<{ group: ProductGroupData }>(id ? `/admin/products/variants/${id}/edit` : null);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;

  return <GroupForm key={data.group.id} group={data.group} />;
}

function GroupForm({ group }: { group: ProductGroupData }) {
  const showUrl = `/products/variants/detail?id=${group.id}`;
  const [values, setValues] = useState({
    name: group.name,
    category: group.category ?? "",
    unit: group.unit,
    option1_name: group.option1_name,
    option2_name: group.option2_name ?? "",
    description: group.description ?? "",
    is_active: group.is_active,
  });
  const [image, setImage] = useState<{ file: File | null; remove: boolean }>({ file: null, remove: false });
  const [errors, setErrors] = useState<ValidationErrors>({});
  const action = useAdminAction();
  const set = (key: keyof typeof values) => (event: { target: { value: string } }) => setValues((v) => ({ ...v, [key]: event.target.value }));

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setErrors({});
    action.mutate(
      {
        method: "PUT",
        path: `/admin/products/variants/${group.id}`,
        body: toFormData({
          ...values,
          remove_image: image.remove,
          ...(image.file ? { image: image.file } : {}),
        }),
      },
      { onError: (e) => setErrors(e.isValidation ? e.errors : {}) },
    );
  };

  const hasErrors = Object.keys(errors).length > 0;

  return (
    <div className="space-y-5">
      <PageHeader back={<BackLink href={showUrl}>{group.name}</BackLink>} title={group.name} summary="Perubahan nama, kategori, dan atribut ikut diterapkan ke nama semua varian." />
      <form onSubmit={submit} noValidate className="space-y-5">
        {hasErrors ? <Alert tone="danger" title="Data belum benar. Periksa isian yang ditandai." /> : null}
        <Card>
          <CardHeader title="Produk Induk" description="Nama, kategori, dan gambar utama yang dipakai bersama semua varian." />
          <CardBody>
            <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
              <Field
                label="Nama Produk"
                required
                className="sm:col-span-2"
                error={first(errors, "name")}
                hint='Nama varian dibentuk otomatis dari nama ini, mis. "Kaos Polos - Merah / L".'
              >
                <Input value={values.name} onChange={set("name")} placeholder="Contoh: Kaos Polos Cotton Combed" />
              </Field>
              <Field label="Kategori" error={first(errors, "category")}>
                <Input value={values.category} onChange={set("category")} placeholder="Atasan" />
              </Field>
              <Field label="Satuan" required error={first(errors, "unit")} hint="Satuan hitung semua varian, mis. pcs atau set.">
                <Input value={values.unit} onChange={set("unit")} />
              </Field>
              <Field label="Nama Atribut Pertama" required error={first(errors, "option1_name")} hint="Jenis pembeda varian, mis. Warna, Model, atau Motif.">
                <Input value={values.option1_name} onChange={set("option1_name")} />
              </Field>
              <Field label="Nama Atribut Kedua" error={first(errors, "option2_name")} hint="Opsional, mis. Ukuran. Kosongkan bila varian hanya dibedakan satu atribut.">
                <Input value={values.option2_name} onChange={set("option2_name")} />
              </Field>
              <Field label="Deskripsi" className="sm:col-span-2" error={first(errors, "description")}>
                <Textarea rows={2} value={values.description} onChange={set("description")} placeholder="Catatan bahan, ukuran, dll. (opsional)" />
              </Field>
              <div className="space-y-1.5 sm:col-span-2">
                <ImagePicker label="Gambar Utama" savedUrl={group.image_url} file={image.file} remove={image.remove} onChange={setImage} error={first(errors, "image")} />
                <p className="text-xs text-stone-500">JPG, PNG, atau WEBP, maks. 4 MB. Dipakai varian yang tidak punya gambar sendiri.</p>
              </div>
              <div className="sm:col-span-2">
                <Checkbox
                  checked={values.is_active}
                  onChange={(e) => setValues((v) => ({ ...v, is_active: e.target.checked }))}
                  label="Produk aktif"
                  description="Varian baru mengikuti status ini."
                />
              </div>
            </div>
          </CardBody>
        </Card>
        {group.has_second_option && values.option2_name.trim() === "" ? (
          <p className="text-xs text-stone-500" role="status">
            Atribut kedua dikosongkan: nilai atribut kedua di semua varian akan dihapus dari namanya.
          </p>
        ) : null}
        <div className="flex flex-col gap-2 sm:flex-row sm:justify-end">
          <Button asChild variant="secondary">
            <Link href={showUrl}>Batal</Link>
          </Button>
          <Button type="submit" variant="primary" loading={action.isPending}>
            <Icons.check /> Simpan Perubahan
          </Button>
        </div>
      </form>
    </div>
  );
}
