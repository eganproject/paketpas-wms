"use client";

import Link from "next/link";
import type { FormEvent } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/attendance/shared";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";

interface PositionFormData {
  position: { id: number; name: string; description: string | null; role_id: number | null; is_active: boolean; employees_count?: number } | null;
  roles: Array<{ id: number; name: string; description: string | null }>;
}

export function PositionFormPage({ id }: { id: string | null }) {
  const isEdit = id !== null;
  const { data, error, refetch, isLoading } = useAdminPage<PositionFormData>(isEdit ? `/admin/job-positions/${id}/edit` : "/admin/job-positions/create");
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/job-positions">Jabatan</BackLink>}
        title={isEdit ? (data?.position ? `Ubah Jabatan ${data.position.name}` : "Ubah Jabatan") : "Tambah Jabatan"}
        summary="Peran bawaan dipakai untuk akun login karyawan dengan jabatan ini."
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : isEdit && !data.position ? (
        <EmptyState title="Jabatan tidak ditemukan" />
      ) : (
        <PositionForm key={data.position?.id ?? "new"} data={data} />
      )}
    </div>
  );
}

function PositionForm({ data }: { data: PositionFormData }) {
  const { can } = useSession();
  const position = data.position;
  const form = useForm({
    name: position?.name ?? "",
    description: position?.description ?? "",
    role_id: position?.role_id ? String(position.role_id) : "",
    is_active: position?.is_active ?? true,
    apply_to_accounts: false,
  });
  const action = useAdminAction();
  const v = form.values;
  const employees = position?.employees_count ?? 0;
  const showApply = Boolean(position) && employees > 0 && can("users.update");

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const body = { name: v.name, description: v.description || null, role_id: v.role_id || null, is_active: v.is_active, ...(showApply && v.apply_to_accounts ? { apply_to_accounts: true } : {}) };
    action.mutate(
      { method: position ? "PUT" : "POST", path: position ? `/admin/job-positions/${position.id}` : "/admin/job-positions", body },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };

  return (
    <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Jabatan" />
          <CardBody className="grid grid-cols-1 gap-5">
            <Field label="Nama jabatan" error={form.error("name")} required>
              <Input value={v.name} onChange={(e) => form.set("name", e.target.value)} placeholder="Packer, Admin Gudang, Supervisor..." maxLength={80} autoFocus />
            </Field>
            <Field label="Keterangan" error={form.error("description")}>
              <Input value={v.description} onChange={(e) => form.set("description", e.target.value)} placeholder="Tugas singkat jabatan ini (opsional)" maxLength={255} />
            </Field>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Peran Bawaan" description="Hak akses tiap peran diatur di menu Pengguna & Akses." />
          <CardBody className="space-y-4">
            <Field
              label="Peran"
              error={form.error("role_id")}
              hint="Saat akun login dibuat atau dihubungkan ke karyawan berjabatan ini, perannya otomatis diisi dengan peran ini. Tetap bisa diubah manual untuk pengecualian."
            >
              <Select
                value={v.role_id}
                onChange={(e) => form.set("role_id", e.target.value)}
                placeholder="Tanpa peran bawaan"
                options={data.roles.map((r) => ({ value: String(r.id), label: r.name }))}
              />
            </Field>
            {showApply ? (
              <div className="rounded-xl border border-line bg-stone-50/60 p-3.5">
                <Checkbox
                  checked={v.apply_to_accounts}
                  onChange={(e) => form.set("apply_to_accounts", e.target.checked)}
                  label={`Terapkan juga ke ${employees} akun karyawan yang sudah ada`}
                  description="Peran akun mereka diganti dengan peran bawaan di atas. Akun super admin tidak diubah."
                />
              </div>
            ) : null}
          </CardBody>
        </Card>
      </div>
      <div className="space-y-5">
        <Card>
          <CardHeader title="Status" />
          <CardBody>
            <Checkbox
              checked={v.is_active}
              onChange={(e) => form.set("is_active", e.target.checked)}
              label="Aktif"
              description="Jabatan nonaktif tidak bisa dipilih untuk karyawan."
            />
          </CardBody>
        </Card>
        <div className="flex justify-end gap-2">
          <Button asChild variant="secondary">
            <Link href="/job-positions">Batal</Link>
          </Button>
          <Button type="submit" loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
        </div>
      </div>
    </form>
  );
}
