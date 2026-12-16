"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/attendance/shared";
import type { PermissionData, RoleData } from "@/components/users/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

interface RoleFormData {
  role?: RoleData | null;
  permissionGroups: Record<string, PermissionData[]>;
  assigned: number[];
  usersCount?: number;
}

/** Sama dengan Alpine di Blade: huruf kecil, selain a-z0-9 jadi "-". */
export function slugify(value: string): string {
  return value
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "");
}

export function RoleFormPage({ id }: { id: string | null }) {
  const isEdit = id !== null;
  const { data, error, refetch, isLoading } = useAdminPage<RoleFormData>(isEdit ? `/admin/roles/${id}/edit` : "/admin/roles/create");
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/roles">Peran</BackLink>}
        title={isEdit ? (data?.role?.name ?? "Ubah Peran") : "Tambah Peran"}
        summary={isEdit ? "Perbarui informasi peran dan hak akses yang dimilikinya." : "Buat kelompok hak akses baru untuk pengguna."}
        actions={
          isEdit && data?.usersCount !== undefined ? (
            <Badge tone="neutral">
              <Icons.users className="size-3" aria-hidden="true" /> {formatNumber(data.usersCount)} pengguna
            </Badge>
          ) : null
        }
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : isEdit && !data.role ? (
        <EmptyState title="Peran tidak ditemukan" />
      ) : (
        <RoleForm key={data.role?.id ?? "new"} data={data} />
      )}
    </div>
  );
}

function RoleForm({ data }: { data: RoleFormData }) {
  const role = data.role ?? null;
  const form = useForm({ name: role?.name ?? "", slug: role?.slug ?? "", description: role?.description ?? "" });
  const [slugLocked, setSlugLocked] = useState(Boolean(role));
  const [selected, setSelected] = useState<number[]>(() => data.assigned.map(Number));
  const action = useAdminAction();
  const groups = Object.entries(data.permissionGroups);
  const allIds = groups.flatMap(([, permissions]) => permissions.map((p) => p.id));

  const toggle = (permissionId: number, checked: boolean) =>
    setSelected((current) => (checked ? [...new Set([...current, permissionId])] : current.filter((x) => x !== permissionId)));

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      {
        method: role ? "PUT" : "POST",
        path: role ? `/admin/roles/${role.id}` : "/admin/roles",
        body: { name: form.values.name, slug: form.values.slug, description: form.values.description || null, permissions: selected },
      },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };

  const buttons = (className: string) => (
    <div className={cn("flex flex-col gap-2 sm:flex-row", className)}>
      <Button type="submit" loading={action.isPending} className="flex-1">
        <Icons.check /> {role ? "Simpan Perubahan" : "Simpan Peran"}
      </Button>
      <Button asChild variant="secondary" className="flex-1">
        <Link href="/roles">Batal</Link>
      </Button>
    </div>
  );

  const permissionsError = form.error("permissions") ?? Object.entries(form.errors ?? {}).find(([k]) => k.startsWith("permissions."))?.[1]?.[0];

  return (
    <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <div className="space-y-5 lg:col-span-1">
        <Card>
          <CardHeader title="Informasi Peran" description="Nama dan identitas peran." />
          <CardBody className="space-y-5">
            <Field label="Nama Peran" error={form.error("name")} required>
              <Input
                value={form.values.name}
                autoFocus
                placeholder="Contoh: Supervisor Gudang"
                onChange={(e) => {
                  form.set("name", e.target.value);
                  if (!slugLocked) form.set("slug", slugify(e.target.value));
                }}
              />
            </Field>
            <Field
              label="Slug"
              hint="Dipakai sebagai identitas unik peran di sistem. Biasanya cukup dibiarkan terisi otomatis dari nama."
              error={form.error("slug")}
              required
            >
              <Input
                value={form.values.slug}
                className="font-mono"
                placeholder="supervisor-gudang"
                onChange={(e) => {
                  setSlugLocked(true);
                  form.set("slug", e.target.value);
                }}
              />
            </Field>
            <Field label="Deskripsi" error={form.error("description")}>
              <Input value={form.values.description} placeholder="Ringkasan tugas peran ini" onChange={(e) => form.set("description", e.target.value)} />
            </Field>
          </CardBody>
        </Card>

        {role?.is_super_admin ? (
          <div className="flex items-start gap-3 rounded-xl bg-blue-50 p-3.5 text-blue-900">
            <Icons.shield className="mt-0.5 size-4 shrink-0 text-blue-600" aria-hidden="true" />
            <div>
              <p className="text-sm font-semibold">Peran super admin</p>
              <p className="mt-0.5 text-sm text-blue-800/80">Peran ini selalu memiliki seluruh hak akses, apa pun pilihan di samping.</p>
            </div>
          </div>
        ) : null}

        {buttons("hidden lg:flex")}
      </div>

      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader
            title="Hak Akses"
            description={`Centang hak akses yang boleh diakses peran ini. ${formatNumber(selected.length)} dari ${formatNumber(allIds.length)} dipilih.`}
            action={
              <div className="flex gap-1">
                <Button type="button" variant="ghost" size="sm" onClick={() => setSelected(allIds)}>
                  Pilih semua
                </Button>
                <Button type="button" variant="ghost" size="sm" onClick={() => setSelected([])}>
                  Kosongkan
                </Button>
              </div>
            }
          />
          {permissionsError ? (
            <p role="alert" className="px-5 pt-4 text-sm font-medium text-red-600 sm:px-6">
              {permissionsError}
            </p>
          ) : null}
          <div className="divide-y divide-line">
            {groups.map(([group, permissions]) => (
              <fieldset key={group} className="px-5 py-5 sm:px-6">
                <legend className="sr-only">{group}</legend>
                <div className="mb-3 flex items-center gap-2" aria-hidden="true">
                  <span className="inline-flex size-8 items-center justify-center rounded-lg bg-stone-50 text-ink ring-1 ring-line">
                    <Icons.key className="size-4" />
                  </span>
                  <h3 className="text-sm font-semibold text-ink">{group}</h3>
                  <span className="text-xs text-stone-400">({permissions.length})</span>
                </div>
                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                  {permissions.map((permission) => (
                    <label key={permission.id} className="flex cursor-pointer items-start gap-3 rounded-xl border border-line p-3 transition hover:bg-stone-50/60">
                      <input
                        type="checkbox"
                        className="mt-0.5 size-4 shrink-0 accent-ink"
                        checked={selected.includes(permission.id)}
                        onChange={(e) => toggle(permission.id, e.target.checked)}
                      />
                      <span className="min-w-0">
                        <span className="block text-sm font-medium text-ink">{permission.name}</span>
                        <span className="block truncate font-mono text-[11px] text-stone-400">{permission.slug}</span>
                      </span>
                    </label>
                  ))}
                </div>
              </fieldset>
            ))}
          </div>
        </Card>
        {buttons("lg:hidden")}
      </div>
    </form>
  );
}
