"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useState, type FormEvent } from "react";
import { toast } from "sonner";
import { Icons } from "@/components/icons";
import { PasswordField } from "@/components/profile/password-field";
import { Avatar, RoleBadge, type UserData } from "@/components/users/shared";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { send, type ApiError } from "@/lib/api";
import { formatDate, formatRelative } from "@/lib/format";

interface ProfileData {
  user: UserData;
}

export default function ProfilePage() {
  const { data, isLoading, error, refetch } = useAdminPage<ProfileData>("/profile");
  return (
    <div className="space-y-5">
      <PageHeader title="Profil Saya" summary="Perbarui informasi akun dan kata sandi Anda." />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <ProfileSummary user={data.user} />
          <div className="space-y-5 lg:col-span-2">
            <ProfileForm key={data.user.updated_at ?? data.user.id} user={data.user} />
            <PasswordForm />
          </div>
        </div>
      )}
    </div>
  );
}

function ProfileSummary({ user }: { user: UserData }) {
  const rows = [
    { icon: Icons.phone, label: "Telepon", value: user.phone || "—" },
    { icon: Icons.calendar, label: "Bergabung", value: formatDate(user.created_at) },
    { icon: Icons.clock, label: "Terakhir masuk", value: user.last_login_at ? formatRelative(user.last_login_at) : "Baru saja" },
  ];
  return (
    <Card className="lg:col-span-1 lg:self-start">
      <CardBody>
        <div className="flex flex-col items-center text-center">
          <Avatar initials={user.initials} size="xl" />
          <h2 className="mt-4 text-lg font-semibold text-ink">{user.name}</h2>
          <p className="text-sm break-all text-stone-500">{user.email}</p>
          {user.role ? (
            <div className="mt-3">
              <RoleBadge role={user.role} />
            </div>
          ) : null}
        </div>
        <dl className="mt-6 space-y-4 border-t border-line pt-6 text-sm">
          {rows.map(({ icon: Icon, label, value }) => (
            <div key={label} className="flex items-center justify-between gap-3">
              <dt className="flex items-center gap-2 text-stone-500">
                <Icon className="size-4 text-stone-300" aria-hidden="true" /> {label}
              </dt>
              <dd className="font-medium text-ink">{value}</dd>
            </div>
          ))}
        </dl>
      </CardBody>
    </Card>
  );
}

function Saved({ show, children }: { show: boolean; children: string }) {
  return (
    <p aria-live="polite" className="text-sm text-emerald-600">
      {show ? children : ""}
    </p>
  );
}

function useFlashTimer() {
  const [shown, setShown] = useState(false);
  const flash = () => {
    setShown(true);
    window.setTimeout(() => setShown(false), 3000);
  };
  return [shown, flash] as const;
}

function ProfileForm({ user }: { user: UserData }) {
  const form = useForm({ name: user.name, email: user.email, phone: user.phone ?? "" });
  const [saved, flash] = useFlashTimer();
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PATCH", path: "/profile", body: { ...form.values, phone: form.values.phone || null } },
      { onSuccess: () => flash(), onError: (e) => form.setErrors(e.errors) },
    );
  };
  return (
    <Card>
      <CardHeader title="Informasi Profil" description="Perbarui nama, email, dan nomor telepon Anda." />
      <CardBody>
        <form onSubmit={submit} noValidate className="space-y-5">
          <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <Field label="Nama Lengkap" error={form.error("name")} required className="sm:col-span-2">
              <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} autoComplete="name" />
            </Field>
            <Field label="Email" error={form.error("email")} required>
              <Input type="email" value={form.values.email} onChange={(e) => form.set("email", e.target.value)} autoComplete="username" />
            </Field>
            <Field label="Nomor Telepon" error={form.error("phone")}>
              <Input value={form.values.phone} onChange={(e) => form.set("phone", e.target.value)} placeholder="08xxxxxxxxxx" inputMode="tel" />
            </Field>
          </div>
          <div className="flex items-center gap-3">
            <Button type="submit" loading={action.isPending}>
              <Icons.check /> Simpan
            </Button>
            <Saved show={saved}>Tersimpan.</Saved>
          </div>
        </form>
      </CardBody>
    </Card>
  );
}

const EMPTY_PASSWORDS = { current_password: "", password: "", password_confirmation: "" };

function PasswordForm() {
  const form = useForm(EMPTY_PASSWORDS);
  const [saved, flash] = useFlashTimer();
  const queryClient = useQueryClient();
  // Laravel mengirim status "password-updated"; teksnya ditulis di sini seperti di Blade.
  const mutation = useMutation({
    mutationFn: () => send("PUT", "/password", form.values),
    onSuccess: async () => {
      form.reset(EMPTY_PASSWORDS);
      toast.success("Kata sandi diperbarui.");
      flash();
      await queryClient.invalidateQueries({ queryKey: ["admin"] });
    },
    onError: (e: ApiError) => {
      if (e.isValidation) form.setErrors(e.errors);
      else if (e.status !== 401) toast.error(e.message);
    },
  });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    mutation.mutate();
  };
  return (
    <Card>
      <CardHeader title="Ubah Kata Sandi" description="Gunakan kata sandi yang panjang dan sulit ditebak." />
      <CardBody>
        <form onSubmit={submit} noValidate className="space-y-5">
          <Field label="Kata Sandi Saat Ini" error={form.error("current_password")} required>
            <PasswordField label="kata sandi saat ini" autoComplete="current-password" value={form.values.current_password} onChange={(v) => form.set("current_password", v)} />
          </Field>
          <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <Field label="Kata Sandi Baru" hint="Minimal 8 karakter." error={form.error("password")} required>
              <PasswordField label="kata sandi baru" autoComplete="new-password" value={form.values.password} onChange={(v) => form.set("password", v)} />
            </Field>
            <Field label="Konfirmasi Kata Sandi" error={form.error("password_confirmation")} required>
              <PasswordField
                label="konfirmasi kata sandi"
                autoComplete="new-password"
                value={form.values.password_confirmation}
                onChange={(v) => form.set("password_confirmation", v)}
              />
            </Field>
          </div>
          <div className="flex items-center gap-3">
            <Button type="submit" loading={mutation.isPending}>
              <Icons.lock /> Perbarui Kata Sandi
            </Button>
            <Saved show={saved}>Kata sandi diperbarui.</Saved>
          </div>
        </form>
      </CardBody>
    </Card>
  );
}
