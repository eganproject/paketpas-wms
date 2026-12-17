"use client";

import type { FormEvent } from "react";
import type { PlanData } from "@/components/billing/shared";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Checkbox, Input } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";

export const LIMIT_FIELDS = [
  ["max_stores", "Maks. toko"],
  ["max_users", "Maks. pengguna"],
  ["max_orders_per_month", "Maks. pesanan/bulan"],
  ["max_skus", "Maks. SKU"],
] as const;

const str = (value: number | null | undefined, fallback = "") => (value === null || value === undefined ? fallback : String(value));

function initial(plan: PlanData | null) {
  return {
    code: "",
    name: plan?.name ?? "",
    price_monthly: str(plan?.price_monthly, "0"),
    price_yearly: str(plan?.price_yearly, "0"),
    trial_days: str(plan?.trial_days),
    max_stores: str(plan?.max_stores),
    max_users: str(plan?.max_users),
    max_orders_per_month: str(plan?.max_orders_per_month),
    max_skus: str(plan?.max_skus),
    sort_order: str(plan?.sort_order, "0"),
    description: plan?.description ?? "",
    is_active: plan?.is_active ?? false,
    modules: [...(plan?.modules ?? [])],
  };
}

/** Form paket (baru bila `plan` null), padanan plans/fields.blade.php. */
export function PlanForm({ plan }: { plan: PlanData | null }) {
  const form = useForm(initial(plan));
  const { session } = useSession();
  const catalog = session?.modules ?? [];
  const action = useAdminAction({ followRedirect: false });
  const v = form.values;
  const submit = (event: FormEvent) => {
    event.preventDefault();
    const nullable = (value: string) => (value.trim() === "" ? null : value);
    const body: Record<string, unknown> = {
      name: v.name,
      price_monthly: v.price_monthly,
      price_yearly: v.price_yearly,
      trial_days: nullable(v.trial_days),
      max_stores: nullable(v.max_stores),
      max_users: nullable(v.max_users),
      max_orders_per_month: nullable(v.max_orders_per_month),
      max_skus: nullable(v.max_skus),
      sort_order: nullable(v.sort_order),
      description: nullable(v.description),
      is_active: v.is_active,
      // Tidak ada yang dicentang = paket tanpa modul tambahan.
      modules: v.modules,
    };
    if (!plan) body.code = v.code;
    action.mutate(
      { method: plan ? "PUT" : "POST", path: plan ? `/admin/platform/plans/${plan.id}` : "/admin/platform/plans", body },
      { onSuccess: () => (plan ? undefined : form.reset(initial(null))), onError: (e) => form.setErrors(e.errors) },
    );
  };
  const toggleModule = (code: string, checked: boolean) =>
    form.set("modules", checked ? [...v.modules.filter((m) => m !== code), code] : v.modules.filter((m) => m !== code));
  const number = (key: keyof ReturnType<typeof initial>, label: string, extra: { required?: boolean; hint?: string; placeholder?: string; money?: boolean } = {}) => (
    <Field label={label} error={form.error(key)} required={extra.required} hint={extra.hint}>
      {extra.money ? (
        <MoneyInput value={String(v[key])} placeholder={extra.placeholder} onValueChange={(raw) => form.set(key, raw)} />
      ) : (
        <Input type="number" min={0} inputMode="numeric" value={String(v[key])} placeholder={extra.placeholder} onChange={(e) => form.set(key, e.target.value)} />
      )}
    </Field>
  );
  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      {!plan ? (
        <Field label="Kode" hint="Unik. Kosongkan untuk dibuat dari nama." error={form.error("code")}>
          <Input value={v.code} onChange={(e) => form.set("code", e.target.value)} className="font-mono" />
        </Field>
      ) : null}
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Field label="Nama" error={form.error("name")} required>
          <Input value={v.name} onChange={(e) => form.set("name", e.target.value)} />
        </Field>
        {number("price_monthly", "Harga bulanan", { required: true, money: true })}
        {number("price_yearly", "Harga tahunan", { required: true, money: true })}
        {number("trial_days", "Hari uji coba", { hint: "Kosong = ikut lama uji coba bawaan sistem." })}
        {LIMIT_FIELDS.map(([key, label]) => (
          <div key={key}>{number(key, label, { placeholder: "tanpa batas" })}</div>
        ))}
        {number("sort_order", "Urutan")}
        <Field label="Keterangan" error={form.error("description")} className="sm:col-span-2">
          <Input value={v.description} onChange={(e) => form.set("description", e.target.value)} />
        </Field>
        <div className="flex items-center sm:col-span-2 xl:col-span-1">
          <Checkbox checked={v.is_active} onChange={(e) => form.set("is_active", e.target.checked)} label="Aktif (bisa dipilih)" />
        </div>
      </div>
      {catalog.length > 0 ? (
        <fieldset className="space-y-2 rounded-xl border border-line p-3" data-plan-modules>
          <legend className="px-1 text-sm font-medium text-ink">Modul tambahan</legend>
          <p className="text-xs text-stone-500">Klien di paket ini hanya bisa memakai modul yang dicentang. Data modul tidak dihapus saat klien pindah paket.</p>
          {catalog.map((module) => (
            <Checkbox
              key={module.code}
              data-module={module.code}
              checked={v.modules.includes(module.code)}
              onChange={(e) => toggleModule(module.code, e.target.checked)}
              label={module.label}
              description={module.description}
            />
          ))}
          {form.error("modules") ? (
            <p role="alert" className="text-xs font-medium text-red-600">
              {form.error("modules")}
            </p>
          ) : null}
        </fieldset>
      ) : null}
      <div className="flex justify-end">
        <Button type="submit" loading={action.isPending}>
          {plan ? (
            <>
              <Icons.check /> Simpan
            </>
          ) : (
            <>
              <Icons.plus /> Buat paket
            </>
          )}
        </Button>
      </div>
    </form>
  );
}
