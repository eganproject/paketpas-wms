"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/attendance/shared";
import { PasswordField } from "@/components/profile/password-field";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatDate, formatRelative } from "@/lib/format";
import { cn } from "@/lib/utils";
import { roleAbilities, type RoleData, type UserData } from "./shared";
import { UserPermissionOverrides, type PermissionOverrideData } from "./user-permissions";

interface LinkableEmployee {
  id: number;
  code: string;
  name: string;
  phone: string | null;
  position: string | null;
  job_position_id: number | null;
  user_id: number | null;
  job_position: { id: number; name: string; role_id: number | null } | null;
}

interface UserFormData extends Partial<PermissionOverrideData> {
  user?: UserData | null;
  roles: RoleData[];
  employees: LinkableEmployee[];
}

const POOL = "abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789";

/** Sandi 10 karakter dari himpunan yang sama dengan Blade (tanpa huruf/angka yang mirip). */
export function generatePassword(length = 10): string {
  const values = new Uint32Array(length);
  globalThis.crypto.getRandomValues(values);
  return Array.from(values, (v) => POOL[v % POOL.length]).join("");
}

export function UserFormPage({ id }: { id: string | null }) {
  const isEdit = id !== null;
  const { data, error, refetch, isLoading } = useAdminPage<UserFormData>(isEdit ? `/admin/users/${id}/edit` : "/admin/users/create");
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/users">Pengguna</BackLink>}
        title={isEdit ? (data?.user?.name ?? "Ubah Pengguna") : "Tambah Pengguna"}
        summary={isEdit ? "Perbarui data, peran, dan status akun pengguna." : "Buat akun baru dan tentukan peran aksesnya."}
        actions={
          isEdit ? (
            <Button asChild variant="secondary">
              <Link href={`/users/detail?id=${id}`}>
                <Icons.eye /> Lihat Detail
              </Link>
            </Button>
          ) : null
        }
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : isEdit && !data.user ? (
        <EmptyState title="Pengguna tidak ditemukan" />
      ) : (
        <>
          <UserForm key={data.user?.id ?? "new"} data={data} />
          {data.user && data.canManagePermissions && data.permissionGroups ? (
            <UserPermissionOverrides
              key={`perm-${data.user.id}-${JSON.stringify(data.overrides)}`}
              userId={data.user.id}
              data={data as PermissionOverrideData}
            />
          ) : null}
        </>
      )}
    </div>
  );
}

function UserForm({ data }: { data: UserFormData }) {
  const user = data.user ?? null;
  const current = user ? data.employees.find((e) => e.user_id === user.id) : undefined;
  const form = useForm({
    employee_id: current ? String(current.id) : "",
    name: user?.name ?? "",
    email: user?.email ?? "",
    phone: user?.phone ?? "",
    password: "",
    password_confirmation: "",
    role_id: user?.role_id ? String(user.role_id) : "",
    is_active: user?.is_active ?? true,
  });
  const [generated, setGenerated] = useState("");
  const [roleNote, setRoleNote] = useState("");
  const action = useAdminAction();
  const v = form.values;
  const showEmployees = data.employees.length > 0 || Boolean(current);

  const pickEmployee = (value: string) => {
    form.set("employee_id", value);
    setRoleNote("");
    const employee = data.employees.find((e) => String(e.id) === value);
    if (!employee) return;
    if (!v.name) form.set("name", employee.name);
    if (!v.phone && employee.phone) form.set("phone", employee.phone);
    const roleId = employee.job_position?.role_id;
    if (roleId && data.roles.some((r) => r.id === roleId)) {
      form.set("role_id", String(roleId));
      setRoleNote(`Peran diisi otomatis dari jabatan ${employee.job_position?.name ?? employee.position}. Boleh diganti kalau perlu.`);
    }
  };

  const make = () => {
    const password = generatePassword();
    setGenerated(password);
    form.set("password", password);
    form.set("password_confirmation", password);
  };

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const body: Record<string, unknown> = {
      name: v.name,
      email: v.email,
      phone: v.phone || null,
      role_id: v.role_id,
      is_active: v.is_active,
      password: v.password,
      password_confirmation: v.password_confirmation,
    };
    // Sama seperti Blade: karyawan hanya dikirim bila kartunya tampil.
    if (showEmployees) body.employee_id = v.employee_id || null;
    action.mutate(
      { method: user ? "PUT" : "POST", path: user ? `/admin/users/${user.id}` : "/admin/users", body },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };

  return (
    <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <div className="space-y-5 lg:col-span-2">
        {showEmployees ? (
          <Card>
            <CardHeader title="Karyawan" description="Hubungkan akun ini ke data karyawan. Peran akan mengikuti jabatannya." />
            <CardBody>
              <Field label="Karyawan" error={form.error("employee_id")} hint="Karyawan yang absen dari HP login dengan akun ini.">
                <Select
                  value={v.employee_id}
                  onChange={(e) => pickEmployee(e.target.value)}
                  placeholder="Bukan karyawan / tidak dihubungkan"
                  options={data.employees.map((e) => {
                    const position = e.job_position?.name ?? e.position;
                    return { value: String(e.id), label: `${e.name} · ${e.code}${position ? ` · ${position}` : ""}` };
                  })}
                />
              </Field>
            </CardBody>
          </Card>
        ) : null}

        <Card>
          <CardHeader title="Informasi Pengguna" description="Data dasar akun pengguna." />
          <CardBody className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <Field label="Nama Lengkap" error={form.error("name")} required className="sm:col-span-2">
              <Input value={v.name} onChange={(e) => form.set("name", e.target.value)} placeholder="Contoh: Budi Santoso" autoFocus autoComplete="name" />
            </Field>
            <Field label="Email" hint="Dipakai untuk masuk ke aplikasi. Harus unik untuk tiap pengguna." error={form.error("email")} required>
              <Input type="email" value={v.email} onChange={(e) => form.set("email", e.target.value)} placeholder="nama@perusahaan.com" autoComplete="email" />
            </Field>
            <Field label="Nomor Telepon" error={form.error("phone")}>
              <Input value={v.phone} onChange={(e) => form.set("phone", e.target.value)} placeholder="08xxxxxxxxxx" inputMode="tel" />
            </Field>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Kata Sandi" description={user ? "Kosongkan jika tidak ingin mengubah kata sandi." : "Minimal 8 karakter, atau biar sistem yang membuatkan."} />
          <CardBody>
            <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
              <Field label="Kata Sandi" error={form.error("password")} required={!user}>
                <PasswordField label="kata sandi" autoComplete="new-password" value={v.password} onChange={(value) => form.set("password", value)} />
              </Field>
              <Field label="Konfirmasi Kata Sandi" error={form.error("password_confirmation")} required={!user}>
                <PasswordField label="konfirmasi kata sandi" autoComplete="new-password" value={v.password_confirmation} onChange={(value) => form.set("password_confirmation", value)} />
              </Field>
            </div>
            <div className="mt-4 flex flex-wrap items-center gap-3">
              <Button type="button" variant="secondary" onClick={make}>
                <Icons.keyRound /> Buatkan kata sandi
              </Button>
              {generated ? (
                <p className="text-sm text-stone-600" aria-live="polite">
                  Catat dan berikan ke pemiliknya:
                  <span className="ml-1 rounded-lg bg-amber-50 px-2 py-1 font-mono font-semibold text-amber-800 ring-1 ring-amber-200 ring-inset">{generated}</span>
                </p>
              ) : null}
            </div>
          </CardBody>
        </Card>
      </div>

      <div className="space-y-5">
        <Card>
          <CardHeader title="Peran & Status" description="Menentukan hak akses pengguna." />
          <CardBody className="space-y-5">
            <fieldset className="space-y-2.5">
              <legend className="mb-2.5 text-sm font-medium text-ink">
                Peran <span className="text-red-600">*</span>
              </legend>
              {data.roles.map((role) => {
                const abilities = roleAbilities(role);
                const checked = v.role_id === String(role.id);
                return (
                  <label
                    key={role.id}
                    className={cn(
                      "flex cursor-pointer gap-3 rounded-xl border p-3.5 transition-colors has-[:focus-visible]:ring-3 has-[:focus-visible]:ring-brand-500/30",
                      checked ? "border-ink bg-stone-50" : "border-line hover:bg-stone-50/60",
                    )}
                  >
                    <input
                      type="radio"
                      name="role_id"
                      value={role.id}
                      checked={checked}
                      onChange={() => form.set("role_id", String(role.id))}
                      className="mt-0.5 size-4 shrink-0 accent-ink"
                    />
                    <span className="min-w-0 flex-1">
                      <span className="block text-sm font-semibold text-ink">{role.name}</span>
                      <span className="mt-0.5 block text-xs leading-relaxed text-stone-500">{role.description || "Tanpa keterangan."}</span>
                      <span className="mt-2 flex flex-wrap gap-1">
                        {(abilities.length ? abilities : ["Hanya melihat"]).map((ability) => (
                          <span key={ability} className="rounded-md bg-stone-100 px-1.5 py-0.5 text-[11px] font-medium text-stone-600">
                            {ability}
                          </span>
                        ))}
                      </span>
                    </span>
                  </label>
                );
              })}
              {roleNote ? <p className="text-xs text-brand-700">{roleNote}</p> : null}
              {form.error("role_id") ? (
                <p role="alert" className="text-xs font-medium text-red-600">
                  {form.error("role_id")}
                </p>
              ) : null}
            </fieldset>
            <div className="rounded-xl border border-line bg-stone-50/50 p-4">
              <Checkbox checked={v.is_active} onChange={(e) => form.set("is_active", e.target.checked)} label="Akun aktif" description="Akun nonaktif tidak dapat masuk ke sistem." />
              {form.error("is_active") ? (
                <p role="alert" className="mt-1 text-xs font-medium text-red-600">
                  {form.error("is_active")}
                </p>
              ) : null}
            </div>
          </CardBody>
        </Card>

        {user ? (
          <Card>
            <CardHeader title="Informasi Sistem" />
            <CardBody>
              <dl className="space-y-3 text-sm">
                <div className="flex items-center justify-between gap-3">
                  <dt className="text-stone-500">Dibuat</dt>
                  <dd className="text-ink">{formatDate(user.created_at)}</dd>
                </div>
                <div className="flex items-center justify-between gap-3">
                  <dt className="text-stone-500">Terakhir masuk</dt>
                  <dd className="text-ink">{user.last_login_at ? formatRelative(user.last_login_at) : "Belum pernah"}</dd>
                </div>
              </dl>
            </CardBody>
          </Card>
        ) : null}

        <div className="flex flex-col gap-2 sm:flex-row">
          <Button type="submit" loading={action.isPending} className="flex-1">
            <Icons.check /> {user ? "Simpan Perubahan" : "Simpan Pengguna"}
          </Button>
          <Button asChild variant="secondary" className="flex-1">
            <Link href="/users">Batal</Link>
          </Button>
        </div>
      </div>
    </form>
  );
}
