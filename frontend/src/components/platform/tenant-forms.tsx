"use client";

import type { FormEvent } from "react";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { PasswordField } from "@/components/profile/password-field";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import type { ModuleOverride } from "@/lib/types";

/** Status modul satu klien: setelan manual dan hasil akhirnya. */
export type TenantModuleState = Record<string, { source: ModuleOverride; enabled: boolean }>;

export interface TenantData {
  id: number;
  name: string;
  slug: string;
  is_active: boolean;
  users_count: number;
  stock_api_token_exists: boolean | null;
  created_at?: string | null;
  updated_at?: string | null;
  // Profil & kontrak (diubah di halaman detail klien).
  contact_name?: string | null;
  contact_phone?: string | null;
  contact_email?: string | null;
  business_type?: string | null;
  city?: string | null;
  address?: string | null;
  notes?: string | null;
  contract_started_on?: string | null;
  contract_months?: number | null;
  contract_months_effective?: number | null;
  contract_ends_on?: string | null;
  in_minimum_contract?: boolean | null;
}

/** Ringkasan per klien di daftar Klien (lihat TenantController::index). */
export interface TenantSummary {
  plan: string | null;
  status: string | null;
  status_label: string | null;
  paid_through: string | null;
  last_login_at: string | null;
}

const EMPTY = { name: "", slug: "", admin_name: "", admin_email: "", admin_password: "" };

export function CreateTenantForm() {
  const form = useForm(EMPTY);
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate({ method: "POST", path: "/admin/platform/tenants", body: form.values }, { onSuccess: () => form.reset(EMPTY), onError: (e) => form.setErrors(e.errors) });
  };
  return (
    <form onSubmit={submit} noValidate>
      <div className="grid gap-4 md:grid-cols-2">
        <Field label="Nama klien" error={form.error("name")} required>
          <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} />
        </Field>
        <Field label="Kode singkat" hint="Unik, huruf kecil. Kosongkan untuk dibuat dari nama." error={form.error("slug")}>
          <Input value={form.values.slug} onChange={(e) => form.set("slug", e.target.value)} className="font-mono" />
        </Field>
        <Field label="Nama admin pertama" error={form.error("admin_name")} required>
          <Input value={form.values.admin_name} onChange={(e) => form.set("admin_name", e.target.value)} />
        </Field>
        <Field label="Email admin pertama" hint="Dipakai untuk login. Harus belum terdaftar di Paketpas." error={form.error("admin_email")} required>
          <Input type="email" value={form.values.admin_email} onChange={(e) => form.set("admin_email", e.target.value)} autoComplete="off" />
        </Field>
        <Field label="Sandi sementara" hint="Minimal 8 karakter. Minta admin klien menggantinya setelah login." error={form.error("admin_password")} required>
          <PasswordField label="sandi sementara" autoComplete="new-password" value={form.values.admin_password} onChange={(v) => form.set("admin_password", v)} />
        </Field>
      </div>
      <div className="mt-4 flex justify-end">
        <Button type="submit" loading={action.isPending}>
          <Icons.plus /> Buat klien
        </Button>
      </div>
    </form>
  );
}

/** " Butuh modul X." bila modul ini hanya terbuka kalau modul lain terbuka. */
function requiresText(requires: string[] | undefined, catalog: { code: string; label: string }[]): string {
  if (!requires?.length) return "";
  const labels = requires.map((code) => catalog.find((m) => m.code === code)?.label ?? code);
  return ` Butuh modul ${labels.join(", ")} juga terbuka.`;
}

export function EditTenantForm({ tenant, modules = {} }: { tenant: TenantData; modules?: TenantModuleState }) {
  const { session } = useSession();
  const catalog = session?.modules ?? [];
  const overrideLabels = session?.module_override_labels ?? { plan: "Ikut paket", on: "Selalu aktif", off: "Selalu mati" };
  const form = useForm({
    name: tenant.name,
    is_active: tenant.is_active,
    modules: {} as Record<string, ModuleOverride>,
  });
  // Pilihan yang belum diubah tetap memakai setelan yang tersimpan.
  const moduleValue = (code: string): ModuleOverride => form.values.modules[code] ?? modules[code]?.source ?? "plan";
  const action = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();
  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (tenant.is_active && !form.values.is_active) {
      const ok = await confirm({
        title: `Nonaktifkan ${tenant.name}?`,
        description: "Semua pengguna klien ini langsung tidak bisa masuk, termasuk aplikasi HP dan API stok.",
        confirmLabel: "Ya, nonaktifkan",
        danger: true,
      });
      if (!ok) return;
    }
    const body = {
      name: form.values.name,
      is_active: form.values.is_active,
      modules: Object.fromEntries(catalog.map((m) => [m.code, moduleValue(m.code)])),
    };
    action.mutate({ method: "PUT", path: `/admin/platform/tenants/${tenant.id}`, body }, { onError: (e) => form.setErrors(e.errors) });
  };
  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      <Field label="Nama klien" error={form.error("name")} required>
        <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} />
      </Field>
      <div>
        <Checkbox
          checked={form.values.is_active}
          onChange={(e) => form.set("is_active", e.target.checked)}
          label="Aktif"
          description="Klien nonaktif: penggunanya tidak bisa login dan token API-nya ditolak."
        />
        {form.error("is_active") ? (
          <p role="alert" className="mt-1 text-xs font-medium text-red-600">
            {form.error("is_active")}
          </p>
        ) : null}
      </div>
      {catalog.map((module) => {
        const state = modules[module.code];
        return (
          <Field
            key={module.code}
            label={`Modul ${module.label}`}
            hint={`Sekarang ${state?.enabled ? "terbuka" : "tertutup"}. "Ikut paket" memakai isi paket langganannya; klien tanpa langganan tetap terbuka.${requiresText(module.requires, catalog)}`}
            error={form.error("modules")}
          >
            <Select
              data-tenant-module-select={module.code}
              value={moduleValue(module.code)}
              onChange={(e) => form.set("modules", { ...form.values.modules, [module.code]: e.target.value as ModuleOverride })}
              options={(Object.keys(overrideLabels) as ModuleOverride[]).map((mode) => ({ value: mode, label: overrideLabels[mode] }))}
            />
          </Field>
        );
      })}
      <Button type="submit" loading={action.isPending}>
        <Icons.check /> Simpan
      </Button>
    </form>
  );
}
